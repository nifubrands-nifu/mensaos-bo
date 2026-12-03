<?php

namespace Tests\Feature;

use App\Models\Terminal;
use App\Services\ConfigService;
use Tests\TestCase;

class RealtimeStatusTest extends TestCase
{
    public function test_terminal_online_window(): void
    {
        $t = new Terminal(['last_seen_at' => now()->subSeconds(30)]);
        $this->assertTrue($t->isOnline());
        $t = new Terminal(['last_seen_at' => now()->subSeconds(200)]);
        $this->assertFalse($t->isOnline());
        $this->assertFalse((new Terminal)->isOnline());
    }

    public function test_storage_dropdown_lists_existing_stores(): void
    {
        $this->assertIsArray(ConfigService::storageNames());
    }
}
