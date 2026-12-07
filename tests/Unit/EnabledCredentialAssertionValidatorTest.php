<?php

namespace Tests\Unit;

use App\Webauthn\EnabledCredentialAssertionValidator;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EnabledCredentialAssertionValidatorTest extends TestCase
{
    #[Test]
    public function standard_base64_assertion_members_are_accepted_as_base64url(): void
    {
        $clientDataJson = "\xfb\xff\xbf\x01";
        $signature = "\xfb\xff\xbf\x01";
        $userHandle = "\xfe\xfe";

        $data = EnabledCredentialAssertionValidator::normalizeResponseEncoding([
            'response' => [
                'clientDataJSON' => base64_encode($clientDataJson),
                'signature' => base64_encode($signature),
                'userHandle' => base64_encode($userHandle),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded('already url safe'),
            ],
        ]);

        $this->assertSame($clientDataJson, Base64UrlSafe::decode($data['response']['clientDataJSON'], true));
        $this->assertSame($signature, Base64UrlSafe::decode($data['response']['signature'], true));
        $this->assertSame($userHandle, Base64UrlSafe::decode($data['response']['userHandle'], true));
        $this->assertSame('already url safe', Base64UrlSafe::decode($data['response']['authenticatorData'], true));
    }
}
