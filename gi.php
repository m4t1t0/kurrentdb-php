<?php
require '/repo/vendor/autoload.php';
use Kurrent\Amphp\AmphpKurrentClient;
$c = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=false');
$stream = 'gi-' . bin2hex(random_bytes(4));
$group = 'group-' . bin2hex(random_bytes(4));
$c->createPersistentSubscription($stream, $group);
$grpcAt = new ReflectionMethod(AmphpKurrentClient::class, 'grpcAt');
$grpcAt->setAccessible(true);
$bc = new ReflectionMethod(AmphpKurrentClient::class, 'bodyChunks');
$bc->setAccessible(true);
$ac = new ReflectionMethod(AmphpKurrentClient::class, 'assertCompleted');
$ac->setAccessible(true);
use Kurrent\Amphp\PersistentSubscriptionsProtocol;
use Kurrent\Amphp\Protobuf;
$response = $grpcAt->invoke($c, null, PersistentSubscriptionsProtocol::path('GetInfo'), [Protobuf::grpcFrame(PersistentSubscriptionsProtocol::getInfoReq($stream, $group))], null);
foreach (Protobuf::grpcFrames($bc->invoke($c, $response)) as $frame) {
    echo "frame: ", bin2hex($frame), "\n";
    var_dump(PersistentSubscriptionsProtocol::parseGetInfoResponse($frame));
}
$ac->invoke($c, $response, 'info');
echo "completed\n";
$c->deletePersistentSubscription($stream, $group);
