<?php
declare(strict_types=1);

namespace OCA\IntraVox\Service\Sanitize;

/**
 * Sanitize URLs used in page widgets (links, buttons, images-by-ref).
 *
 * Allowed schemes:
 *   - http(s) — external web links
 *   - mailto: — "email us" actions
 *   - tel:    — click-to-call on mobile
 *   - sms:    — click-to-text on mobile
 *   - /       — root-relative paths inside this Nextcloud instance
 *   - #       — same-page anchors
 *
 * Anything else (javascript:, data:, file:, xmpp:, matrix:, bare domains)
 * is replaced with an empty string so renderers can omit it gracefully.
 * mailto/tel/sms have no JavaScript execution path and are part of the
 * default URL allowlist of DOMPurify and HTMLPurifier.
 *
 * Spaces and what is outside ASCII are percent-encoded, the host included (a
 * browser reads that host as its xn-- name). Around an address, spaces and
 * invisible characters are dropped; in a phone number, spaces and all that is
 * outside ASCII. What is already encoded stays as it is.
 */
final class UrlSanitizer {
    /** A space or a byte outside ASCII. */
    private const SPACES_AND_NON_ASCII = '/[ \x80-\xFF]+/';

    public function sanitize(string $url): string {
        // A paste leaves invisible characters around an address, and in a phone number.
        $url = preg_replace('/^[\p{Z}\p{Cc}\p{Cf}]+|[\p{Z}\p{Cc}\p{Cf}]+$/u', '', $url) ?? $url;
        $url = preg_replace_callback(
            '/^(?:tel|sms):[^?]+/i',
            static fn (array $number): string => preg_replace(self::SPACES_AND_NON_ASCII, '', $number[0]),
            $url,
        );
        $url = preg_replace_callback(
            self::SPACES_AND_NON_ASCII,
            static fn (array $run): string => rawurlencode($run[0]),
            $url,
        );
        $url = filter_var($url, FILTER_SANITIZE_URL);
        if ($url === false || $url === '') {
            return '';
        }
        // Last, on the text that goes to the page: a change after this could make a scheme.
        if (!preg_match('#^(https?://|mailto:|tel:|sms:|/|\#)#i', $url)) {
            return '';
        }
        return $url;
    }
}
