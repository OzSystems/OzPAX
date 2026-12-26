<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_version_is_in_the_footers_and_on_the_maps(): void
    {
        config(['app.version' => '9.8.7']);

        foreach (['/', '/credits', '/stats', '/flights/live', '/flights/heatmap'] as $url) {
            $this->get($url)->assertOk()->assertSee('v9.8.7', false);
        }
    }
}
