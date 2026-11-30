<?php
// Replay goprobe's EXACT captured append frames through our amphp transport.
// If the server rejects these (it accepted them from the Go client), the
// variable is our transport metadata, not the message bytes.
require __DIR__ . '/vendor/autoload.php';

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Interceptor\RemoveRequestHeader;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;

final class ContentStream implements \IteratorAggregate, \Amp\ByteStream\ReadableStream
{
    private array $chunks;
    private int $chunkIndex = -1;
    private bool $closed = false;

    public function __construct(array $chunks) { $this->chunks = $chunks; }
    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        $this->chunkIndex++;
        return $this->chunks[$this->chunkIndex] ?? null;
    }
    public function getIterator(): \Traversable { foreach ($this->chunks as $c) yield $c; }
    public function close(): void { $this->closed = true; }
    public function isClosed(): bool { return $this->closed; }
    public function isReadable(): bool { return !$this->closed; }
    public function onClose(\Closure $onClose): void { $onClose(); }
}

$failure = null;
$result = null;
$work = function () use (&$failure, &$result) {
    try {
        // the EXACT test path: generated encoder, random uuid
        $frames = \Kurrent\Amphp\StreamsProtocol::appendFrames(
            'contract-' . \bin2hex(\random_bytes(4)),
            'no_stream',
            [['uuid' => \Kurrent\EventData::newId(), 'data' => \json_encode(['orderId' => 7]), 'type' => 'contract-says-hello', 'contentType' => 'application/json', 'metadata' => null]],
        );
        $options = null;
        $proposed = null;
        $result = null;

        $client = (new HttpClientBuilder())
            ->intercept(new RemoveRequestHeader('accept'))
            ->intercept(new RemoveRequestHeader('accept-encoding'))
            ->build();
        // EXACT failing-path replication: the readiness GET on the same
        // connection BEFORE the append (the test client does this)
        $health = $client->request(new Request('http://kurrentdb:2113/health/live'));
        $health->getBody()->buffer();

        $request = new Request('http://kurrentdb:2113/event_store.client.streams.Streams/Append', 'POST');
        $request->setProtocolVersions(['2']);
        $request->setHeader('content-type', 'application/grpc');
        $request->setHeader('te', 'trailers');
        $request->setHeader('grpc-timeout', '30000000u');
        $request->setHeader('user-agent', 'replay-probe');
        $request->setHeader('requires-leader', 'true');
        $request->setHeader('grpc-timeout', \getenv('GRPC_TIMEOUT') ?: '30000000u');
        foreach ($frames as $i => $frame) {
            \error_log('[DEBUG-c7f2] frame ' . $i . ': ' . \bin2hex($frame)); // [DEBUG-c7f2]
        }
        $request->setBody(StreamedContent::fromStream(new ContentStream($frames)));
        $request->setTransferTimeout(30);
        $request->setInactivityTimeout(20);
        $request->setBodySizeLimit(0);

        $response = $client->request($request);
        $trailers = $response->getTrailers()->await();
        $status = $trailers->getHeader('grpc-status') ?? (string) ($response->getHeader('grpc-status') ?? '?');
        $message = $trailers->getHeader('grpc-message') ?? $response->getHeader('grpc-message');
        $body = '';
        while (null !== $chunk = $response->getBody()->read()) {
            $body .= $chunk;
        }
        $result = "grpc-status=$status message=" . ($message ?? '(none)') . ' body=' . \bin2hex(\substr($body, 0, 60));
    } catch (\Throwable $error) {
        $failure = $error;
    }
};

$future = \Amp\async($work);
$suspension = \Revolt\EventLoop::getSuspension();
$future->finally(static fn () => $suspension->resume());
$suspension->suspend();

if ($failure) {
    fwrite(STDERR, 'FAIL: ' . $failure->getMessage() . "\n");
    exit(1);
}
echo "RESULT: $result\n";
