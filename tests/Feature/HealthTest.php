<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_up_answers_only_while_the_database_does(): void
    {
        $this->get('/up')->assertOk();

        config([
            'app.debug' => false, // with it on, Laravel shows the error page instead
            'database.default' => 'broken',
            'database.connections.broken' => ['driver' => 'sqlite', 'database' => storage_path('no-such-database.sqlite'), 'prefix' => ''],
        ]);
        $this->get('/up')->assertStatus(500)->assertDontSee('no-such-database');
    }
}
