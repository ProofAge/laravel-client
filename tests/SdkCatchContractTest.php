<?php

namespace ProofAge\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use ProofAge\Laravel\Exceptions\ProofAgeException as LaravelProofAgeException;
use ProofAge\Laravel\Exceptions\ValidationException as LaravelValidationException;
use ProofAge\Laravel\Facades\ProofAge;
use ProofAge\Laravel\Middleware\VerifyWebhookSignature;
use ProofAge\Laravel\ProofAgeClient;
use ProofAge\Sdk\Exceptions\AuthenticationException;
use ProofAge\Sdk\Exceptions\BadRequestException;
use ProofAge\Sdk\Exceptions\ConflictException;
use ProofAge\Sdk\Exceptions\NotFoundException;
use ProofAge\Sdk\Exceptions\PaymentRequiredException;
use ProofAge\Sdk\Exceptions\PermissionException;
use ProofAge\Sdk\Exceptions\ProofAgeException as SdkProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\ServerException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use Symfony\Component\Process\Process;

/*
 * This package throws the SDK's exception classes, and its three pre-0.7 Laravel names are
 * aliases of SDK classes (src/Exceptions/aliases.php). Two halves are pinned here: every kind of
 * error the SDK can raise comes out of this package's client unchanged, and the old names still
 * catch, including in a process that never loaded them before the `catch`.
 */
class SdkCatchContractTest extends TestCase
{
    public function test_every_sdk_exception_class_is_what_this_package_throws(): void
    {
        $triggers = self::triggers();

        foreach (self::sdkExceptionClasses() as $class) {
            $this->assertArrayHasKey($class, $triggers, "No trigger for {$class}: add one, so a new SDK error kind cannot be skipped.");

            $thrown = $this->thrownBy($triggers[$class]);

            // The webhook failure is the one real subclass: it adds render() for Laravel's handler.
            $this->assertInstanceOf($class, $thrown, "{$class} must be what this package throws for its kind of error.");

            if ($class !== WebhookVerificationException::class) {
                $this->assertSame($class, $thrown::class, "{$class}: the object is the SDK's own class, not a Laravel subclass of it.");
            }
        }
    }

    public function test_the_old_names_catch_in_a_process_that_only_loaded_the_autoloader(): void
    {
        $process = new Process([PHP_BINARY, __DIR__.'/Support/catch-by-old-names.php', dirname(__DIR__).'/vendor/autoload.php']);
        $process->run();

        $this->assertStringNotContainsString('MISSED', $process->getOutput());
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('ok ProofAge\Laravel\Exceptions\AuthenticationException', $process->getOutput());
    }

    public function test_a_handler_callback_typed_on_an_old_name_fires(): void
    {
        $this->app->make(ExceptionHandler::class)->renderable(
            fn (LaravelValidationException $e) => response('mine', 499)
        );

        Http::fake(['api.test.com/*' => Http::response(['message' => 'invalid', 'errors' => ['a' => ['b']]], 422)]);
        config(['proofage.retry_attempts' => 1]);
        $this->app['router']->get('/boom', fn () => ProofAge::workspace()->get());

        $this->get('/boom')->assertStatus(499)->assertSee('mine');
    }

    public function test_an_old_name_can_be_constructed_called_statically_and_extended(): void
    {
        $this->assertSame(SdkProofAgeException::class, (new LaravelProofAgeException('x'))::class);

        Http::swap(new HttpFactory);
        Http::fake(['api.test.com/*' => Http::response(['errors' => ['name' => ['required']]], 422)]);
        $sdkResponse = $this->thrownBy(fn () => self::client()->workspace()->get())->getResponse();

        $error = LaravelValidationException::fromResponse($sdkResponse);

        $this->assertSame(['name' => ['required']], $error->getErrors());
        $this->assertSame(ValidationException::class, $error::class);

        $custom = new class('x') extends LaravelProofAgeException {};

        $this->assertInstanceOf(SdkProofAgeException::class, $custom);
    }

    public function test_requiring_a_stub_file_declares_nothing(): void
    {
        foreach (['ProofAgeException', 'AuthenticationException', 'ValidationException'] as $name) {
            require __DIR__."/../src/Exceptions/{$name}.php";

            $this->assertSame(
                "ProofAge\\Sdk\\Exceptions\\{$name}",
                (new \ReflectionClass("ProofAge\\Laravel\\Exceptions\\{$name}"))->getName(),
            );
        }
    }

    /** @return list<class-string<SdkProofAgeException>> */
    private static function sdkExceptionClasses(): array
    {
        $directory = dirname((new \ReflectionClass(SdkProofAgeException::class))->getFileName());
        $classes = [];

        foreach (glob($directory.'/*.php') as $file) {
            $class = 'ProofAge\\Sdk\\Exceptions\\'.basename($file, '.php');

            if (class_exists($class) && is_a($class, SdkProofAgeException::class, true)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /** @return array<class-string, \Closure(): mixed> */
    private static function triggers(): array
    {
        $status = fn (int $status, array $body = ['message' => 'nope']) => function () use ($status, $body) {
            Http::swap(new HttpFactory);
            Http::fake(['api.test.com/*' => Http::response($body, $status)]);

            return self::client()->workspace()->get();
        };

        return [
            SdkProofAgeException::class => function () {
                // A configuration failure is the base class: there is no HTTP status to name a kind.
                return new ProofAgeClient(['api_key' => 'k', 'base_url' => 'https://api.test.com']);
            },
            BadRequestException::class => $status(400),
            AuthenticationException::class => $status(401),
            PaymentRequiredException::class => $status(402),
            PermissionException::class => $status(403),
            NotFoundException::class => $status(404),
            ConflictException::class => $status(409),
            ValidationException::class => $status(422, ['message' => 'invalid', 'errors' => ['a' => ['b']]]),
            RateLimitException::class => $status(429, ['error' => ['code' => 'REAUTH_RATE_LIMITED']]),
            ServerException::class => $status(500),
            TransportException::class => function () {
                Http::swap(new HttpFactory);
                Http::fake(function () {
                    throw new ConnectionException('Connection refused');
                });

                return self::client()->workspace()->get();
            },
            WebhookVerificationException::class => function () {
                (new VerifyWebhookSignature)->handle(
                    Request::create('/webhook', 'POST', [], [], [], [], '{}'),
                    fn () => response('ok'),
                );
            },
        ];
    }

    private static function client(): ProofAgeClient
    {
        Sleep::fake();

        return new ProofAgeClient([
            'api_key' => 'test-api-key',
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
            'version' => 'v1',
            'retry_attempts' => 1,
            'retry_delay' => 0,
        ]);
    }

    private function thrownBy(callable $action): \Throwable
    {
        try {
            $action();
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('Expected an exception to be thrown.');
    }
}
