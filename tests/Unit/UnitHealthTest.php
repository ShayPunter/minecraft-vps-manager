<?php

namespace Tests\Unit;

use App\Servers\UnitHealth;
use PHPUnit\Framework\TestCase;

class UnitHealthTest extends TestCase
{
    public function test_it_reads_a_running_unit(): void
    {
        $health = UnitHealth::parse("1764444600\nActiveState=active\nSubState=running\nResult=success\nExecMainStatus=0\nActiveEnterTimestamp=@1764444000\n1\n");

        $this->assertNotNull($health);
        $this->assertTrue($health->isRunning());
        $this->assertFalse($health->isComingBack());
        $this->assertSame(600, $health->uptimeSeconds());
        $this->assertTrue($health->listening);
    }

    public function test_it_reads_a_failed_unit_with_nothing_listening(): void
    {
        $health = UnitHealth::parse("1764444600\nActiveState=failed\nSubState=failed\nResult=exit-code\nExecMainStatus=1\nActiveEnterTimestamp=\n0\n");

        $this->assertNotNull($health);
        $this->assertFalse($health->isRunning());
        $this->assertSame('exit-code', $health->result);
        $this->assertSame('1', $health->exitStatus);
        $this->assertNull($health->uptimeSeconds());
        $this->assertFalse($health->listening);
    }

    public function test_systemds_own_restart_counts_as_coming_back(): void
    {
        $health = UnitHealth::parse("1764444600\nActiveState=activating\nSubState=auto-restart\nResult=exit-code\nExecMainStatus=1\nActiveEnterTimestamp=@0\n0\n");

        $this->assertNotNull($health);
        $this->assertTrue($health->isComingBack());
        $this->assertNull($health->activeSince);
    }

    public function test_anything_else_is_refused(): void
    {
        $this->assertNull(UnitHealth::parse(''));
        $this->assertNull(UnitHealth::parse("Failed to connect to bus\n"));
        $this->assertNull(UnitHealth::parse("1764444600\n0\n"));
    }
}
