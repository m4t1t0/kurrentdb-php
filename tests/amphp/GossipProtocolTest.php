<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\GossipProtocol;
use PHPUnit\Framework\TestCase;

/**
 * Gossip cluster-discovery ranking (v0.3) — unit-level, since a multi-node
 * cluster is not in the CI harness (a single node answers gossip with
 * itself; the ranking order is what a real cluster exercises).
 */
final class GossipProtocolTest extends TestCase
{
    private const LEADER = 8;
    private const PRE_LEADER = 7;
    private const FOLLOWER = 6;
    private const CLONE = 5;
    private const READ_ONLY_REPLICA = 14;
    private const PRE_READ_ONLY_REPLICA = 13;
    private const MANAGER = 9;
    private const SHUTTING_DOWN = 10;

    /** @return list<array{state:int,alive:bool,address:string,port:int}> */
    private function members(array ...$rows): array
    {
        return \array_map(static fn (array $row): array => [
            'state' => $row[0],
            'alive' => $row[1],
            'address' => $row[2],
            'port' => 2113,
        ], $rows);
    }

    public function testLeaderPreferencePicksTheLeaderFirst(): void
    {
        $members = $this->members(
            [self::FOLLOWER, true, 'follower-node'],
            [self::LEADER, true, 'leader-node'],
            [self::CLONE, true, 'clone-node'],
        );

        self::assertSame('leader-node:2113', GossipProtocol::choose($members, 'leader'));
    }

    public function testFollowerPreferenceSkipsTheLeaderUntilNoFollowerRemains(): void
    {
        $members = $this->members(
            [self::LEADER, true, 'leader-node'],
            [self::FOLLOWER, true, 'follower-node'],
        );
        self::assertSame('follower-node:2113', GossipProtocol::choose($members, 'follower'));

        // only the leader alive: the leader is the fallback (a one-node cluster)
        self::assertSame('leader-node:2113', GossipProtocol::choose(
            $this->members([self::LEADER, true, 'leader-node']),
            'follower',
        ));
    }

    public function testReadOnlyReplicaPreferenceExcludesReadWriteNodes(): void
    {
        $members = $this->members(
            [self::LEADER, true, 'leader-node'],
            [self::READ_ONLY_REPLICA, true, 'ro-node'],
            [self::PRE_READ_ONLY_REPLICA, true, 'pre-ro-node'],
        );

        self::assertSame('ro-node:2113', GossipProtocol::choose($members, 'readonlyreplica'));
        // the read-only states are NOT candidates for the read-write preferences
        self::assertSame('leader-node:2113', GossipProtocol::choose($members, 'leader'));
    }

    public function testDeadMembersAndManagersNeverQualify(): void
    {
        $members = $this->members(
            [self::LEADER, false, 'dead-leader'],
            [self::MANAGER, true, 'manager-node'],
            [self::SHUTTING_DOWN, true, 'shutting-node'],
            [self::FOLLOWER, true, 'live-follower'],
        );

        self::assertSame('live-follower:2113', GossipProtocol::choose($members, 'leader'));
    }

    public function testHostileRowsAreSkippedNotFatal(): void
    {
        // one malformed member address must NOT abort discovery when valid
        // rows exist (a hostile/stale member cannot brick the client)
        $members = $this->members(
            [self::LEADER, true, 'node/1'],           // path smuggle
            [self::FOLLOWER, true, 'evil@internal'],  // userinfo smuggle
            [self::LEADER, true, 'good-node'],        // the one valid row
        );

        self::assertSame('good-node:2113', GossipProtocol::choose($members, 'leader'));
    }

    public function testNoQualifyingMemberYieldsNull(): void
    {
        self::assertNull(GossipProtocol::choose($this->members([self::LEADER, false, 'dead']), 'leader'));
        self::assertNull(GossipProtocol::choose([], 'leader'));
    }

    public function testRandomPreferenceAlwaysYieldsALiveReadWriteNode(): void
    {
        $members = $this->members(
            [self::LEADER, true, 'leader-node'],
            [self::FOLLOWER, true, 'follower-node'],
            [self::READ_ONLY_REPLICA, true, 'ro-node'],
        );

        $chosen = [];
        for ($i = 0; $i < 20; $i++) {
            $chosen[] = GossipProtocol::choose($members, 'random');
        }

        foreach (\array_unique($chosen) as $node) {
            self::assertContains($node, ['leader-node:2113', 'follower-node:2113'], 'random never picks read-only nodes');
        }
    }
}
