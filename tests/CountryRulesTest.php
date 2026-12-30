<?php

declare(strict_types=1);

namespace Ipwho\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Ipwho\Laravel\Facades\Ipwho;
use Ipwho\Laravel\Http\Middleware\AllowCountries;
use Ipwho\Laravel\Http\Middleware\BlockCountries;
use Ipwho\Laravel\Http\Middleware\LookupVisitor;
use Ipwho\Laravel\IpInfo;
use LogicException;

class CountryRulesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);

        $ok = fn () => 'ok';

        $router->middleware('ipwho')->group(function () use ($router, $ok) {
            $router->get('/blocked', $ok)->middleware('ipwho.block:de');
            $router->get('/legal', $ok)->middleware(BlockCountries::using(['DE'], status: 451));
            $router->get('/other', $ok)->middleware('ipwho.block:FR');
            $router->get('/eu', $ok)->middleware('ipwho.allow:DE,FR');
            $router->get('/au', $ok)->middleware(AllowCountries::using('AU'));
            $router->get('/lenient', $ok)->middleware(['ipwho.allow:AU', 'ipwho.block:DE']);
            $router->get('/strict', $ok)->middleware('ipwho.block:DE,unknown=block');
            $router->get('/empty-allow', $ok)->middleware('ipwho.allow');
            $router->get('/bad-code', $ok)->middleware('ipwho.block:UK');
        });

        $router->get('/no-lookup', $ok)->middleware('ipwho.block:DE');
        $router->get('/wrong-order', $ok)->middleware(['ipwho.block:DE', 'ipwho']);
    }

    public function test_block_refuses_a_listed_country_and_lets_others_through(): void
    {
        $blocked = $this->visit('91.0.0.1', '/blocked')->assertStatus(403);
        $this->assertStringContainsString('no-store', (string) $blocked->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $blocked->headers->get('Cache-Control'));

        $this->visit('91.0.0.1', '/legal')->assertStatus(451);
        $this->visit('91.0.0.1', '/other')->assertOk();
    }

    public function test_allow_lets_through_only_the_listed_countries(): void
    {
        $this->visit('91.0.0.1', '/eu')->assertOk();
        $this->visit('91.0.0.1', '/au')->assertStatus(403);
    }

    public function test_an_unknown_country_is_let_through_unless_unknown_is_block(): void
    {
        $this->reply = fn () => Http::response([], 500);

        $this->visit('91.0.0.1', '/lenient')->assertOk();
        $this->visit('91.0.0.1', '/strict')->assertStatus(403);

        config(['ipwho.unknown' => 'block']);
        $this->visit('91.0.0.1', '/other')->assertStatus(403);
    }

    public function test_a_rule_holds_for_every_spelling_of_its_path(): void
    {
        foreach (['/blocked', '/blocked/', '/blocked?x=1', '/%62locked', '/blocked.json', '/BLOCKED', '//blocked'] as $path) {
            $this->assertNotSame(200, $this->visit('91.0.0.1', $path)->getStatusCode(), $path);
        }

        $this->call('HEAD', '/blocked', server: ['HTTP_X_FORWARDED_FOR' => '91.0.0.1'])->assertStatus(403);
    }

    public function test_a_custom_refusal(): void
    {
        Ipwho::refuseUsing(fn (Request $request, IpInfo $visitor, int $status) => redirect('/sorry?from='.$visitor->countryCode));

        $response = $this->visit('91.0.0.1', '/blocked')->assertRedirect('/sorry?from=DE');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_custom_refusal_that_returns_nothing_still_refuses(): void
    {
        $ran = 0;
        Ipwho::refuseUsing(function () use (&$ran) {
            $ran++;
        });

        $this->visit('91.0.0.1', '/blocked')->assertStatus(403);
        $this->assertSame(1, $ran);
    }

    public function test_a_rule_without_the_lookup_is_an_error_not_a_silent_pass(): void
    {
        foreach (['/no-lookup', '/wrong-order'] as $path) {
            $response = $this->visit('91.0.0.1', $path)->assertStatus(500);

            $this->assertInstanceOf(LogicException::class, $response->exception);
            $this->assertStringContainsString('add the "ipwho" middleware before it', $response->exception->getMessage());
        }
    }

    public function test_mistakes_in_a_rule_are_errors(): void
    {
        foreach (['/empty-allow', '/bad-code'] as $path) {
            $response = $this->visit('91.0.0.1', $path)->assertStatus(500);

            $this->assertInstanceOf(InvalidArgumentException::class, $response->exception, $path);
        }

        $mistakes = [
            fn () => BlockCountries::using(['Germany']),
            fn () => BlockCountries::using(['UK']),
            fn () => BlockCountries::using(['EU']),
            fn () => AllowCountries::using([]),
            fn () => BlockCountries::using(['DE'], unknown: 'deny'),
            fn () => BlockCountries::using(['DE'], status: 200),
        ];

        foreach ($mistakes as $index => $mistake) {
            try {
                $mistake();
                $this->fail("mistake {$index} was accepted");
            } catch (InvalidArgumentException $error) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(BlockCountries::class.':', BlockCountries::using(explode(',', '')));
    }

    public function test_an_app_wide_rule(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->pushMiddleware(LookupVisitor::class);
        $kernel->pushMiddleware(BlockCountries::using('DE'));

        $this->visit('91.0.0.1')->assertStatus(403);
        $this->visit('91.0.0.1', '/blocked')->assertStatus(403);
        $this->assertCount(1, $this->calls);
    }
}
