<?php

namespace App\Identity;

use Illuminate\Support\Str;

final readonly class CoreProfile
{
    public function __construct(
        public string $id,
        public string $name,
        public string $email,
        public string $accountId,
    ) {}

    public static function fromResponse(mixed $payload): self
    {
        $data = is_array($payload) ? ($payload['data'] ?? null) : null;
        $email = is_array($data) ? ($data['email'] ?? null) : null;
        $account = is_array($data) ? ($data['account'] ?? null) : null;
        // An explicit negative identity state denies access. An incomplete or
        // malformed response does not establish that a session was revoked.
        if ((is_array($email) && ($email['verified'] ?? null) === false)
            || (is_array($account) && ((isset($account['status']) && $account['status'] !== 'active')
                || (isset($account['type']) && $account['type'] !== 'individual')))) {
            throw new IdentityFailure();
        }
        if (!is_array($data) || !is_array($email) || !is_array($account)
            || !self::validId($data['caona_user_id'] ?? null) || !self::validId($account['public_id'] ?? null)
            || ($account['type'] ?? null) !== 'individual' || ($account['status'] ?? null) !== 'active'
            || ($email['verified'] ?? null) !== true || !is_string($email['address'] ?? null)
            || strlen($email['address']) > 255 || !filter_var($email['address'], FILTER_VALIDATE_EMAIL)
            || !is_string($data['display_name'] ?? null) || trim($data['display_name']) === ''
            || mb_strlen($data['display_name']) > 255) {
            throw new IdentityFailure(true);
        }

        return new self($data['caona_user_id'], trim($data['display_name']), Str::lower(trim($email['address'])), $account['public_id']);
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $value) === 1;
    }
}
