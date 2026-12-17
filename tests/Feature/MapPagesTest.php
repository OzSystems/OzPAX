<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_map_url_opens_the_one_map_page_on_its_own_view(): void
    {
        foreach (['/flights/live' => 'live', '/flights/past' => 'past-flights', '/flights/recent' => 'recent', '/flights/heatmap' => 'heatmap'] as $url => $view) {
            $this->get($url)
                ->assertOk()
                ->assertSee('<body data-view="'.$view.'">', false)
                ->assertSee('js/maps.js', false)
                ->assertSee('data-view="live"', false)
                ->assertSee('data-view="heatmap"', false);
        }
    }

    public function test_the_view_modules_are_versioned_in_the_import_map(): void
    {
        $page = $this->get('/flights/recent')->getContent();

        foreach (['map-base', 'live', 'past-flights', 'recent', 'heatmap'] as $module) {
            $this->assertMatchesRegularExpression('#"[^"]*/js/'.$module.'\.js":"[^"]*/js/'.$module.'\.js\?v=\d+"#', $page);
        }
    }
}
