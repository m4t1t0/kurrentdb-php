<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Event_store\Client\PBEmpty;
use Event_store\Client\Gossip\ClusterInfo;
use Event_store\Client\Gossip\MemberInfo;
use Kurrent\Exception\KurrentException;

/**
 * Wire access for the gossip service (`event_store.client.gossip.Gossip/Read`
 * — a unary call returning ClusterInfo{repeated MemberInfo members=1}).
 * Cluster discovery (v0.3): seeds are probed with this, the surviving member
 * list is ranked per the connection string's nodePreference, and the client
 * binds to the winner.
 */
final class GossipProtocol
{
    /** gRPC method path: `/event_store.client.gossip.Gossip/Read`. */
    public static function path(): string
    {
        return '/event_store.client.gossip.Gossip/Read';
    }

    /** Read(GossipReq=Empty): an empty request message, framed. */
    public static function readFrame(): string
    {
        return Protobuf::grpcFrame((new PBEmpty())->serializeToString());
    }

    /**
     * Parse ClusterInfo into plain member rows
     * (gossip.proto MemberInfo: instance_id=1, time_stamp=2, state=3,
     * is_alive=4, http_end_point=5{address=1, port=2}).
     *
     * @return list<array{state:int,alive:bool,address:string,port:int}>
     */
    public static function parseClusterInfo(string $msg): array
    {
        $info = new ClusterInfo();
        try {
            $info->mergeFromString($msg);
        } catch (\Exception $error) {
            throw new KurrentException('malformed ClusterInfo frame', 0, $error);
        }

        $members = [];
        foreach ($info->getMembers() as $member) {
            /** @var MemberInfo $member */
            $endPoint = $member->getHttpEndPoint();
            $members[] = [
                'state' => $member->getState(), // VNodeState enum (int)
                'alive' => $member->getIsAlive(),
                'address' => $endPoint?->getAddress() ?? '',
                'port' => $endPoint?->getPort() ?? 0,
            ];
        }

        return $members;
    }

    /**
     * Rank candidates per the connection string's nodePreference and return
     * the best endpoint (`host:port`), or null when nothing qualifies.
     *
     * @param list<array{state:int,alive:bool,address:string,port:int}> $members
     */
    public static function choose(array $members, string $nodePreference): null|string
    {
        $ranked = self::rank($members, $nodePreference);

        return $ranked[0] ?? null;
    }

    /**
     * Rank candidates per the connection string's nodePreference and return
     * ALL qualifying endpoints best-first (the caller verifies reachability
     * down the list — a member's advertised address may be unreachable, e.g.
     * loopback in a container topology).
     *
     * VNodeState ranking (gossip.proto): the read-only states are excluded
     * UNLESS the preference asks for them; dead members never qualify.
     * Known-good states only — unknown enum values (newer servers) fall to
     * the end rather than crashing discovery.
     *
     * @param list<array{state:int,alive:bool,address:string,port:int}> $members
     * @return list<string> `host:port` authorities, best first
     */
    public static function rank(array $members, string $nodePreference): array
    {
        // VNodeState: Initializing=0, DiscoverLeader=1, Unknown=2, PreReplica=3,
        // CatchingUp=4, Clone=5, Follower=6, PreLeader=7, Leader=8, Manager=9,
        // ShuttingDown=10, Shutdown=11, ReadOnlyLeaderless=12,
        // PreReadOnlyReplica=13, ReadOnlyReplica=14, ResigningLeader=15
        $readOnly = [12, 13, 14];
        $rankings = [
            'leader' => [8, 7, 1, 6, 5, 4, 3], // Leader, PreLeader, DiscoverLeader, Follower, Clone, CatchingUp, PreReplica
            'follower' => [6, 5, 4, 3, 8, 7, 1], // Follower, Clone, CatchingUp, PreReplica, then the leader as fallback
            'readonlyreplica' => [14, 13, 12], // ReadOnlyReplica, PreReadOnlyReplica, ReadOnlyLeaderless
        ];

        if ($nodePreference === 'random') {
            $candidates = \array_values(\array_filter($members, static fn (array $m): bool => $m['alive'] && !\in_array($m['state'], $readOnly, true)));
            \shuffle($candidates);
        } else {
            $ranking = $rankings[$nodePreference] ?? $rankings['leader'];
            $candidates = \array_values(\array_filter($members, static fn (array $m): bool => $m['alive'] && \in_array($m['state'], $ranking, true)));
            \usort($candidates, static fn (array $a, array $b): int => \array_search($a['state'], $ranking, true) <=> \array_search($b['state'], $ranking, true));
        }

        $authorities = [];
        foreach ($candidates as $candidate) {
            if ($candidate['address'] !== '' && $candidate['port'] > 0) {
                $authorities[] = $candidate['address'] . ':' . $candidate['port'];
            }
        }

        return $authorities;
    }
}
