<?php

namespace Tests\Feature;

use App\Models\Alias;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BlocklistOneClickTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected Alias $alias;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser();
        $this->alias = Alias::factory()->create(['user_id' => $this->user->id]);
    }

    #[Test]
    public function one_click_block_email_only_blocks_the_signed_email(): void
    {
        $url = URL::temporarySignedRoute('block_email_post', now()->addDays(30), ['alias' => $this->alias->id, 'email' => 'sender@example.com']);

        $this->post($url, ['email' => 'friend@example.com', 'List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(['sender@example.com'], $this->user->blockedSenders()->pluck('value')->all());
    }

    #[Test]
    public function one_click_block_domain_only_blocks_the_signed_domain(): void
    {
        $url = URL::temporarySignedRoute('block_domain_post', now()->addDays(30), ['alias' => $this->alias->id, 'domain' => 'example.com']);

        $this->post($url, ['domain' => 'gmail.com', 'List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(['example.com'], $this->user->blockedSenders()->pluck('value')->all());
    }

    #[Test]
    public function one_click_block_domain_cannot_block_an_alias_domain(): void
    {
        $url = URL::temporarySignedRoute('block_domain_post', now()->addDays(30), ['alias' => $this->alias->id, 'domain' => 'anonaddy.me']);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertUnprocessable();

        $this->assertSame(0, $this->user->blockedSenders()->count());
    }

    #[Test]
    public function one_click_block_has_its_own_rate_limit_counter(): void
    {
        Route::post('/test-unnamed-throttle', fn () => '')->middleware('throttle:6,1');

        // A random client address keeps these Redis counters away from other tests and later runs
        $this->withServerVariables(['REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)]);

        foreach (range(1, 6) as $attempt) {
            $this->post('/test-unnamed-throttle')->assertOk();
        }

        $url = URL::temporarySignedRoute('block_email_post', now()->addDays(30), ['alias' => $this->alias->id, 'email' => 'sender@example.com']);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(['sender@example.com'], $this->user->blockedSenders()->pluck('value')->all());
    }
}
