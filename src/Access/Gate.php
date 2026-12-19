<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Access;

/**
 * How a shipped section asks AccessControlInterface before it does anything: the user acting, or the
 * refusal to answer with (403), coded NO_USER when the host supplied none (blank, or only spaces),
 * USER_TOO_LONG when the user is longer than a stamp keeps (USER_MAX characters, the schema's updated_by)
 * and NOT_ALLOWED when the user may not use the section. Each controller asks inside its own try: an access
 * control that throws is answered as any failure, 500, the cause in the server log.
 */
final class Gate
{
    /** The most characters a user may have: what updated_by and a practice data source's owner keep. */
    public const int USER_MAX = 255;

    /**
     * @return array{0: ?string, 1: ?array{0: int, 1: array{error: string, error_code: string}}} [the user, null] or [null, the refusal]
     */
    public static function check(AccessControlInterface $access, string $section): array
    {
        $user = $access->user();
        // Only spaces is no user, whatever the access control: never a name to stamp a rule with.
        if (trim($user) === '') {
            return [null, [403, ['error' => 'The host did not supply the current user (updated_by).', 'error_code' => 'NO_USER']]];
        }
        $length = self::length($user);
        if ($length > self::USER_MAX) {
            return [null, [403, ['error' => "The host supplied a user of $length characters; at most " . self::USER_MAX . ' are kept (updated_by).', 'error_code' => 'USER_TOO_LONG']]];
        }
        if (!$access->allows($user, $section)) {
            $shown = json_encode($user, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return [null, [403, ['error' => "The user $shown may not use the $section section.", 'error_code' => 'NOT_ALLOWED']]];
        }
        return [$user, null];
    }

    /** Characters, as a database counts them; text that is not UTF-8 counts its bytes, never fewer. */
    private static function length(string $user): int
    {
        $characters = preg_match_all('/./su', $user);
        return $characters === false ? strlen($user) : $characters;
    }
}
