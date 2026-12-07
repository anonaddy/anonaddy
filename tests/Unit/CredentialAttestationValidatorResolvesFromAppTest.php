<?php

namespace Tests\Unit;

use App\Webauthn\EnabledCredentialAssertionValidator;
use LaravelWebauthn\Services\Webauthn\CredentialAssertionValidator;
use LaravelWebauthn\Services\Webauthn\CredentialAttestationValidator;
use LaravelWebauthn\Services\Webauthn\CredentialRepository;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CredentialAttestationValidatorResolvesFromAppTest extends TestCase
{
    #[Test]
    public function credential_attestation_validator_is_loaded_from_vendor(): void
    {
        $filename = (new \ReflectionClass(CredentialAttestationValidator::class))->getFileName();

        $this->assertIsString($filename);
        $this->assertStringContainsString('vendor/asbiin/laravel-webauthn/', $filename);
    }

    #[Test]
    public function credential_assertion_validator_is_loaded_from_the_application(): void
    {
        $this->assertInstanceOf(
            EnabledCredentialAssertionValidator::class,
            app(CredentialAssertionValidator::class)
        );
    }

    #[Test]
    public function credential_repository_is_loaded_from_app_services(): void
    {
        $filename = (new \ReflectionClass(CredentialRepository::class))->getFileName();

        $this->assertIsString($filename);
        $this->assertStringEndsWith('app/Services/CredentialRepository.php', $filename);
    }
}
