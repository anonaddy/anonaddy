<?php

namespace App\Webauthn;

use Illuminate\Contracts\Auth\Authenticatable as User;
use LaravelWebauthn\Services\Webauthn;
use LaravelWebauthn\Services\Webauthn\CredentialAssertionValidator;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\PublicKeyCredential;

/**
 * Only accept assertions from security keys the user has left enabled.
 */
class EnabledCredentialAssertionValidator extends CredentialAssertionValidator
{
    /**
     * Validate an authentication request, accepting the standard base64 that older copies of the login script sent.
     *
     * @param  array<string, mixed>  $data
     */
    public function __invoke(?User $user, array $data): bool
    {
        return parent::__invoke($user, self::normalizeResponseEncoding($data));
    }

    /**
     * Re-encode the binary response members as unpadded base64url, which webauthn-lib requires.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeResponseEncoding(array $data): array
    {
        foreach (['authenticatorData', 'clientDataJSON', 'signature', 'userHandle'] as $member) {
            if (isset($data['response'][$member]) && is_string($data['response'][$member])) {
                $data['response'][$member] = rtrim(strtr($data['response'][$member], '+/', '-_'), '=');
            }
        }

        return $data;
    }

    /**
     * Get the enabled credential source from user and public key.
     */
    protected function getKey(?User $user, PublicKeyCredential $publicKeyCredential)
    {
        $credentialId = $publicKeyCredential->rawId;

        return (Webauthn::model())::where(
            fn ($query) => $query->where('credentialId', Base64UrlSafe::encode($credentialId))
                ->orWhere('credentialId', Base64UrlSafe::encodeUnpadded($credentialId))
        )->where(
            fn ($query) => $user !== null ? $query->where('user_id', $user->getAuthIdentifier()) : $query
        )
            ->where('enabled', true)
            ->firstOrFail();
    }
}
