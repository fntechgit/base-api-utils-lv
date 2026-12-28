<?php namespace libs\utils;

/**
 * Keeps credentials out of log lines.
 *
 * A log line may say which token a request carried, never the token itself: logs are read by
 * more people, and kept for longer, than a token is valid.
 *
 * - tokenFingerprint() names a token so its lines can be told apart from another token's.
 * - describeTokenInfo() says who a token belongs to, from an allow-list of fields.
 * - redactSecrets() removes credentials from text built elsewhere, such as the message of a
 *   Guzzle exception, which contains the URL and with it ?access_token=.
 * - RedactingLogProcessor applies redactSecrets() to every record of a log channel, whoever
 *   wrote the line.
 *
 * redactSecrets() knows the shapes listed in steps() and nothing else: of a credential that
 * stands alone in a sentence it finds only a long value after a credential's name ("access
 * token", "client secret"). Where the value is known, log its fingerprint instead of passing the
 * text through it. When in doubt it redacts: a hidden word is the cheaper mistake.
 *
 * It is the PHP counterpart of base_api_utils.log_redaction, with the same fingerprint, so one
 * token can be followed across the services, and every shape that module finds. It also finds
 * what the PHP services write and that module does not look for: the Cookie headers, PHP's
 * Php-Auth-Pw header, and a credential named in a sentence by a name other than "token".
 */
final class LogRedaction
{
    public const REDACTED = '[REDACTED]';

    private const FINGERPRINT_LENGTH = 12;

    /**
     * The fields of a token info that say who is calling. Anything else, the token and the
     * user's name and email included, is left out.
     */
    private const TOKEN_INFO_FIELDS = ['client_id', 'application_type', 'user_id', 'expires_in', 'error_code'];

    /**
     * @var array<int, array{string, string|callable}>|null
     */
    private static ?array $steps = null;

    /**
     * A short name for a token that cannot be turned back into it: the first hex characters of
     * its SHA-256, so every line about one token carries the same value and lines about another
     * token carry a different one.
     */
    public static function tokenFingerprint(mixed $token): string
    {
        if (is_int($token) || is_float($token) || $token instanceof \Stringable) $token = (string)$token;
        if (!is_string($token) || $token === '') return 'none';
        return 'sha256:' . substr(hash('sha256', $token), 0, self::FINGERPRINT_LENGTH);
    }

    /**
     * The text of $value with the credentials it can recognise replaced. Text with none is unchanged.
     * A text that cannot be read through (PCRE gave up on it) is replaced whole.
     */
    public static function redactSecrets(mixed $value): string
    {
        $text = self::text($value);
        foreach (self::steps() as [$pattern, $replacement]) {
            $text = is_string($replacement)
                ? preg_replace($pattern, $replacement, $text)
                : preg_replace_callback($pattern, $replacement, $text, flags: PREG_UNMATCHED_AS_NULL);
            if ($text === null) return sprintf('%s (redaction failed: %s)', self::REDACTED, preg_last_error_msg());
        }
        return $text;
    }

    /**
     * What may be logged about a token info: who is calling and the token's fingerprint. For a
     * refusal, its status (error_code) and its error code (error). The IDP's description of a
     * refusal is never logged: OpenStackID writes the refused token into it.
     */
    public static function describeTokenInfo(mixed $token_info): string
    {
        if (!is_array($token_info)) return is_null($token_info) ? 'null' : sprintf('<%s>', get_debug_type($token_info));

        $described = [];
        foreach (self::TOKEN_INFO_FIELDS as $name) {
            if (array_key_exists($name, $token_info)) $described[$name] = self::plain($token_info[$name]);
        }
        $error = $token_info['error'] ?? null;
        if (!empty($error)) {
            // an OAuth2 error code (invalid_token, invalid_grant). Free text is not one
            $described['error'] = is_string($error) && preg_match('/\A[a-z_]{1,40}\z/', $error) === 1 ? $error : self::REDACTED;
        }
        if (array_key_exists('access_token', $token_info)) {
            $described['token'] = self::tokenFingerprint($token_info['access_token']);
        }
        return implode(', ', array_map(fn($name, $value) => $name . '=' . $value, array_keys($described), $described));
    }

    private static function plain(mixed $value): string
    {
        return match (true) {
            is_null($value) => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value), is_string($value) => (string)$value,
            default => sprintf('<%s>', get_debug_type($value)),
        };
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_null($value), is_scalar($value), $value instanceof \Stringable => (string)$value,
            is_array($value) => (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            default => sprintf('<%s>', get_debug_type($value)),
        };
    }

    /**
     * The patterns, in the order they are applied, each with what it writes in place of a match.
     *
     * They read bytes, not UTF-8 (no /u): a log line may hold any bytes, and PCRE refuses a text
     * that is not valid UTF-8. The loops over a value are possessive (*+, ++): each step of such a
     * loop would otherwise keep a place to come back to, and a long value used up the stack PCRE's
     * JIT gets.
     */
    private static function steps(): array
    {
        if (!is_null(self::$steps)) return self::$steps;

        // A name is a credential's when it holds one of these words: access_token, client_secret,
        // service_token, accessToken, api_key, private_key. The name is a whole word, taken in one
        // piece: the second lookahead captures it and the back-reference repeats it, so a match
        // that fails after the name does not try the name again one character shorter. auth-pw is
        // the header PHP gives the password of a Basic authorization in (Php-Auth-Pw, PHP_AUTH_PW).
        $credential = '(?:token|secret|password|passwd|(?:api|private)[_-]?key|auth[_-]pw)';
        $name = '(?<![\w-])(?=[\w-]*?' . $credential . ')(?=(?P<word>[\w-]+))(?P=word)';

        // name=value, name: value, "name": "value", 'name': b'value'. A quoted value ends at the
        // quote it began with, whatever it holds; backslashes before a quote are JSON inside a
        // JSON string. A quote that never closes takes the rest of its line. A value with no
        // quotes ends at a space or at the next query-string parameter.
        $separator = <<<'RE'
            (?P<separator>\\*["']?\s*[=:]\s*)(?![=:])
            RE;
        $assigned_value = <<<'RE'
            (?:(?P<open>b?\\*(?P<quote>["']))(?:\\.|(?!(?P=quote))[^\\\n])*+(?:(?P<close>(?P=quote))|[^\n]*)|[^\s&]+)
            RE;
        $assignment = '`(?P<name>' . $name . ')' . $separator . '(?P<value>' . $assigned_value . ')`i';

        // name%3Dvalue: a URL carried inside another URL's parameter.
        $encoded_assignment = '`(?P<name>' . $name . ')%3D(?:(?!%26)[^&\s])++`i';

        // Authorization, as a header or an array entry, up to its value.
        $authorization = <<<'RE'
            authorization\\*["']?\s*[:=]\s*(?:\\*["']\s*)?
            RE;
        // Authorization: Digest username="...", response="...": every parameter, to the end of the line.
        $digest = '`\b(' . $authorization . 'digest\s+)[^\r\n]+`i';
        // Authorization: Bearer <token>, Authorization: Basic <base64 of id:secret>.
        $authorization_value = <<<'RE'
            (?!digest\s)[^\s"',;&]+
            RE;
        $header = '`\b(' . $authorization . '(?:(?:bearer|basic|negotiate|token)\s+)?)' . $authorization_value . '`i';

        // Bearer <token> on its own. The length keeps "bearer header" in a sentence as it is.
        $bearer = '`\b(bearer\s+)[A-Za-z0-9\-._~+/]{12,}=*`i';
        // "Access token <token> is expired!", "client secret <secret>": a credential named in a
        // sentence, as the PHP services write it. The length keeps "token revoked" and a
        // fingerprint (sha256:...) as they are. After its first twenty characters the value runs
        // to the next space, quote or closing punctuation, whatever it holds. A second name of
        // twenty characters or more ("refresh_token service_refresh_token <token>") goes with
        // the value: alone it would be taken for it, and the token after it would be left.
        $named_again = '(?:(?=[\w-]*?' . $credential . ')[\w-]{20,}\s+)?';
        $credential_in_a_sentence = '`(' . $name . '\s+)' . $named_again . '[A-Za-z0-9\-._~+/]{20,}[^\s"\'<>,;)}\]\\\\]*`i';
        // Cookie: a=b; c=d and Set-Cookie: every cookie, to the end of the line.
        $cookie = '`\b((?:set-)?cookie\\\\*["\']?\s*[:=]\s*)[^\r\n]+`i';
        // scheme://user:password@host. The user may be empty (redis://:password@host), and the
        // password runs to the last @ before the path, because it may hold one.
        $url_password = '`\b([a-z][a-z0-9+.-]{1,20}://[^/\s:@?#]*:)[^\s/?#]*(?=@)`i';

        $kept = '${1}' . self::REDACTED;
        // A fingerprint is not a credential: token=sha256:2e6a931d428f, as describeTokenInfo()
        // writes it, is left as it is. Only when the fingerprint is the whole value, with at most
        // the punctuation that closes a sentence or a structure after it.
        $fingerprint_only = '`\A["\']?sha256:[0-9a-f]{12}["\',;.)}\]]*\z`';
        $assigned = static fn(array $match): string => match (true) {
            preg_match($fingerprint_only, $match['value']) === 1 => $match[0],
            is_null($match['quote']) => $match['name'] . $match['separator'] . self::REDACTED,
            default => $match['name'] . $match['separator'] . $match['open'] . self::REDACTED . $match['close'],
        };

        return self::$steps = [
            [$digest, $kept],
            [$cookie, $kept],
            [$header, $kept],
            [$assignment, $assigned],
            [$encoded_assignment, '${1}%3D' . self::REDACTED],
            [$bearer, $kept],
            [$credential_in_a_sentence, $kept],
            [$url_password, $kept],
        ];
    }
}
