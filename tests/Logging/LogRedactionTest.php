<?php namespace Tests\Logging;

use libs\utils\LogRedaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The cases of base-api-utils' tests/test_log_redaction.py, so both libraries redact the same shapes,
 * and the shapes only the PHP services write.
 */
final class LogRedactionTest extends TestCase
{
    // Fake values, with no run of hex characters a fingerprint could contain by chance.
    private const TOKEN = 'tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv';
    private const OTHER_TOKEN = 'tok-FAKE-MnBvCxZlKjHgFdSaPoIuYtRe';
    // What must never survive a redaction, whole or in part: the end of a secret that a pattern cut short.
    private const TAIL = 'TAIL-zQxWvUtS';

    /**
     * @return string[] the parts of $secret found in $text
     */
    private static function leaks(string $secret, string $text, int $size = 6): array
    {
        $found = [];
        for ($start = 0; $start <= strlen($secret) - $size; $start++) {
            $part = substr($secret, $start, $size);
            if (str_contains($text, $part)) $found[] = $part;
        }
        return $found;
    }

    // token fingerprint

    public function testAFingerprintIsTheStartOfTheTokensSha256(): void
    {
        $this->assertSame(
            'sha256:' . substr(hash('sha256', self::TOKEN), 0, 12),
            LogRedaction::tokenFingerprint(self::TOKEN)
        );
    }

    public function testAFingerprintHoldsNoPartOfTheToken(): void
    {
        $this->assertSame([], self::leaks(self::TOKEN, LogRedaction::tokenFingerprint(self::TOKEN)));
    }

    public function testTwoTokensGiveTwoFingerprints(): void
    {
        $this->assertNotSame(
            LogRedaction::tokenFingerprint(self::TOKEN),
            LogRedaction::tokenFingerprint(self::OTHER_TOKEN)
        );
    }

    public static function missingTokens(): array
    {
        return ['null' => [null], 'an empty string' => [''], 'false' => [false], 'an array' => [['a']]];
    }

    #[DataProvider('missingTokens')]
    public function testAMissingTokenIsNamedAsMissing(mixed $missing): void
    {
        $this->assertSame('none', LogRedaction::tokenFingerprint($missing));
    }

    public function testATokenThatIsTheTextZeroHasAFingerprint(): void
    {
        $this->assertSame('sha256:' . substr(hash('sha256', '0'), 0, 12), LogRedaction::tokenFingerprint('0'));
    }

    // redact secrets

    public function testAnAccessTokenInAUrlIsRedactedAndTheRestIsKept(): void
    {
        $text = sprintf(
            '404 Client Error: Not Found for url: https://api.example.com/api/v1/summits/7?access_token=%s&page=2',
            self::TOKEN
        );

        $redacted = LogRedaction::redactSecrets($text);

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringContainsString('access_token=' . LogRedaction::REDACTED, $redacted);
        $this->assertStringContainsString('https://api.example.com/api/v1/summits/7', $redacted);
        $this->assertStringContainsString('page=2', $redacted);
    }

    public static function credentialParameters(): array
    {
        return [['token'], ['refresh_token'], ['id_token'], ['client_secret'], ['password']];
    }

    #[DataProvider('credentialParameters')]
    public function testOtherCredentialParametersAreRedacted(string $param): void
    {
        $redacted = LogRedaction::redactSecrets(
            sprintf('Max retries exceeded with url: /oauth2/introspection?%s=%s', $param, self::TOKEN)
        );

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringContainsString($param . '=' . LogRedaction::REDACTED, $redacted);
    }

    public function testAJsonBodyWithATokenIsRedactedAndItsOtherFieldsAreKept(): void
    {
        $text = sprintf('http content b\'{"access_token":"%s","client_id":"abc","expires_in":7080}\'', self::TOKEN);

        $redacted = LogRedaction::redactSecrets($text);

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringContainsString('"client_id":"abc"', $redacted);
        $this->assertStringContainsString('"expires_in":7080', $redacted);
    }

    /**
     * Each text holds a secret that ends in TAIL. A pattern that stops early leaves the tail behind.
     */
    public static function textsWithASecret(): array
    {
        return [
            // a quote of the other kind, or an escaped quote, inside a quoted value
            ['{"client_secret": "prefix\'%s"}'],
            ['{"client_secret": "prefix\\"%s"}'],
            ["{'password': 'pre\"%s'}"],
            ["password='two words %s'"],
            // a quote that never closes: the value runs to the end of its line
            ["password='two words %s"],
            ['{"client_secret": "two words %s'],
            // punctuation inside a query-string value
            ['url: /x?password=pre)%s&a=1'],
            ['url: /x?access_token=pre]%s'],
            ["url: /x?token=pre'%s"],
            // the ways a value is written
            ["access_token='%s'"],
            ["TokenResponse(access_token='%s', expires_in=3600)"],
            ["{'access_token': b'%s'}"],
            ['access_token: %s'],
            ['token = %s'],
            // JSON inside a JSON string
            ['{"body": "{\\"access_token\\": \\"%s\\"}"}'],
            // a URL inside a URL
            ['redirect_uri=https%%3A%%2F%%2Fa%%2Fb%%3Faccess_token%%3D%s%%26page%%3D2'],
            // the Authorization header
            ['Authorization: Basic %s'],
            ['Authorization: Bearer %s'],
            ["'Authorization': 'Bearer %s'"],
            ['Authorization:      Bearer %s'],
            ['"Authorization" : "Basic %s"'],
            ['{\\"Authorization\\": \\"Bearer %s\\"}'],
            // a bearer token on its own
            ['sent Bearer 0123456789ab%s to the API'],
            // a Digest header: every one of its parameters
            ['Authorization: Digest username="operator", response="%s"'],
            // a password in a connection URL: with a user, with none, and with an @ inside it
            ['amqp://user:%s@rabbit:5672/vhost'],
            ['redis://:%s@cache:6379/0'],
            ['amqp://user:pre@%s@rabbit:5672/vhost'],
            // a token named in a sentence, as OpenStackID writes it
            ['Access token %s-0123456789abcdef is expired!'],
            ['access token %s-0123456789abcdef does not belongs to client id client-abc'],
            ['PermissionDenied: Access token %s-0123456789abcdef. '],
            // a credential named in a sentence by another name, as the PHP services write it
            ['validate client secret %s-0123456789abcdef - provide client secret'],
            ['createAccessTokenFromRefreshToken refresh_token %s-0123456789abcdef scope openid profile'],
            ['checkAccessTokenAudience access_token %s-0123456789abcdef current_ip 10.0.0.1'],
            ['id mux-id-1 secret %s-0123456789abcdef'],
            ['summit 7 token id mux-id-1 token secret %s-0123456789abcdef mail_to operator@example.com'],
            // a name of twenty characters or more, right after another name
            ['createAccessTokenFromRefreshToken service_refresh_token %s-0123456789abcdef scope openid'],
            // a value in a sentence that holds a character a token never has
            ['validate client secret 0123456789abcdefghij:%s - provide client secret'],
            ['setPassword password 0123456789abcdefghij@%s'],
            ['createAccessTokenFromRefreshToken refresh_token 0123456789abcdefghij%%2B%s scope openid'],
            // the other headers that carry a credential
            ['Cookie: openstackid_session=%s; theme=dark'],
            ['Set-Cookie: openstackid_session=%s; path=/; httponly'],
            ['{"cookie":["openstackid_session=%s"]}'],
            ['Php-Auth-Pw: %s'],
            // names that only contain the word
            ['service_token=%s'],
            ['"accessToken": "%s"'],
            ['api_key=%s'],
            ['private_key=%s'],
            // the way summit-api writes the signing key Mux answers with
            ['SummitService::generateMUXPrivateKey summit 7 key {"id":"mux-key-1","private_key":"%s"}'],
            // a value that only begins like a fingerprint
            ['token=sha256:2e6a931d428f%s'],
            ['token=sha256:2e6a931d428f-%s'],
            // a fingerprint with something after it
            ['token=sha256:2e6a931d428f,%s'],
            ['token=sha256:2e6a931d428f;%s'],
            ['token="sha256:2e6a931d428f %s"'],
            ["{'token': 'sha256:2e6a931d428f,%s'}"],
        ];
    }

    #[DataProvider('textsWithASecret')]
    public function testNoPartOfASecretIsLeft(string $text): void
    {
        $redacted = LogRedaction::redactSecrets(sprintf($text, self::TAIL));

        $this->assertSame([], self::leaks(self::TAIL, $redacted), $redacted);
        $this->assertStringContainsString(LogRedaction::REDACTED, $redacted);
    }

    public static function textsAroundASecret(): array
    {
        return [
            ['url: /x?password=secret&a=1', 'a=1'],
            ['redirect_uri=https%3A%2F%2Fa%3Faccess_token%3Dsecret%26page%3D2', '%26page%3D2'],
            ["TokenResponse(access_token='secret', expires_in=3600)", 'expires_in=3600'],
            ['amqp://user:secret@rabbit:5672/vhost', 'amqp://user:'],
            ['amqp://user:secret@rabbit:5672/vhost', '@rabbit:5672/vhost'],
            ['Authorization: Basic c2VjcmV0', 'Authorization: Basic '],
            ['redis://:secret@cache:6379/0', 'redis://:'],
            ['redis://:secret@cache:6379/0', '@cache:6379/0'],
            ['amqp://user:pre@secret@rabbit:5672/vhost', '@rabbit:5672/vhost'],
            ['Access token 0123456789abcdefghijklmnop is expired!', 'is expired!'],
            ["Authorization: Digest username=\"u\", response=\"r\"\nnext line", 'next line'],
            ["password='a quote that never closes\nnext line", 'next line'],
            ["Cookie: a=secret; b=c\r\nAccept: application/json", 'Accept: application/json'],
            ['id mux-id-1 secret 0123456789abcdefghijklmnop', 'id mux-id-1 secret '],
            ['Access token 0123456789abcdefghijklmnop, then the next one', ', then the next one'],
            ['{"message":"refresh token 0123456789abcdefghijklmnop\\"","status":401}', '\\"","status":401}'],
            ['createAccessTokenFromRefreshToken refresh_token 0123456789abcdefghijklmnop scope openid', 'createAccessTokenFromRefreshToken refresh_token '],
        ];
    }

    #[DataProvider('textsAroundASecret')]
    public function testWhatIsAroundASecretIsKept(string $text, string $kept): void
    {
        $this->assertStringContainsString($kept, LogRedaction::redactSecrets($text));
    }

    public function testADigestHeaderKeepsNoUserName(): void
    {
        $redacted = LogRedaction::redactSecrets('Authorization: Digest username="operator@example.com", response="abc"');

        $this->assertStringNotContainsString('operator@example.com', $redacted);
    }

    public function testAQuoteThatNeverClosesDoesNotStall(): void
    {
        $text = "password='" . str_repeat('\\', 34) . self::TAIL;

        $started = hrtime(true);
        $redacted = LogRedaction::redactSecrets($text);

        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        $this->assertSame([], self::leaks(self::TAIL, $redacted));
    }

    public function testAQuoteThatNeverClosesGetsNoClosingQuote(): void
    {
        $this->assertSame(
            "password='" . LogRedaction::REDACTED,
            LogRedaction::redactSecrets("password='two words secret")
        );
    }

    public static function longTexts(): array
    {
        return [
            'backslashes and a long tail' => [str_repeat("password='" . str_repeat('\\', 2000) . ' ', 20) . str_repeat('x', 100_000)],
            // One long word: a name must not be tried again from every character of it.
            'a name repeated' => [str_repeat('tokentoken', 2000)],
            'a long word before a name' => [str_repeat('a-', 20_000) . 'token=x'],
            'many @ in a URL' => ['amqp://u:' . str_repeat('a@', 20_000) . 'host/x'],
            // One run of spaces: two parts of the Authorization patterns could each read it.
            'a long gap before a scheme' => ['Authorization:' . str_repeat(' ', 20_000) . 'Bearer example'],
            'a header with no value' => ['Authorization:' . str_repeat(' ', 20_000)],
            'a quoted header with no value' => ["'Authorization': '" . str_repeat(' ', 20_000)],
            // Many names, each opening a quote that never closes. A request path can be written this way.
            'quotes that never close in a path' => [str_repeat("token=\\'&", 7_000)],
            'quotes that never close in a sentence' => [str_repeat('token=\\"aaa ', 5_000)],
            'escaped JSON cut short' => [str_repeat('\\"access_token\\": \\"aaaa\\", ', 2_500)],
        ];
    }

    #[DataProvider('longTexts')]
    public function testALongTextIsRedactedQuickly(string $text): void
    {
        $started = hrtime(true);
        $redacted = LogRedaction::redactSecrets($text);

        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        $this->assertStringNotContainsString('redaction failed', $redacted);
    }

    public static function veryLongValues(): array
    {
        return [
            'quoted' => ['password="' . str_repeat('a b', 200_000) . self::TAIL . '"'],
            'in an encoded URL' => ['u=x%3Faccess_token%3D' . str_repeat('a', 600_000) . self::TAIL],
        ];
    }

    /**
     * One value longer than the stack PCRE's JIT gets: a loop that keeps a place to come back to
     * at each step runs out of it. Without the JIT, PCRE counts its steps and gives up on a value
     * this long: the text is then replaced whole, never written as it was.
     */
    #[DataProvider('veryLongValues')]
    public function testAVeryLongValueIsNeverLeftInTheText(string $text): void
    {
        $started = hrtime(true);
        $redacted = LogRedaction::redactSecrets($text);

        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        $this->assertSame([], self::leaks(self::TAIL, $redacted));
        $this->assertStringStartsNotWith('u=x%3Faccess_token%3Da', $redacted);
        $this->assertLessThan(200, strlen($redacted));
        if (ini_get('pcre.jit')) $this->assertStringNotContainsString('redaction failed', $redacted);
    }

    public static function textsWithNoSecret(): array
    {
        return [
            ["Retry attempt 2: HTTPSConnectionPool(host='idp', port=443): Read timed out. (read timeout=30)"],
            ['Invalid bearer header. No credentials provided.'],
            ['Invalid bearer header. Token string should not contain spaces.'],
            ['basic authentication is not supported'],
            ['AccessTokenService::validate failed'],
            ['POST https://idp.example.com/oauth2/token answered 500'],
            ['Access token revoked, expired or insufficient permissions (HTTP 401).'],
            ['AccessTokenService::validate sha256:2e6a931d428f cache hit'],
            ['OAuth2Authentication::authenticate access_token sha256:2e6a931d428f'],
            ['GET http://127.0.0.1:40725/api/v1/things answered 500'],
            ['Authorization:   '],
            // A fingerprint under a credential's name, as describeTokenInfo writes it.
            ['AccessTokenService::get client_id=client-abc, user_id=42, token=sha256:2e6a931d428f'],
            ["{'token': 'sha256:2e6a931d428f'}"],
            ['/x?access_token=sha256:2e6a931d428f&page=2'],
            // The way summit-api names a token in a sentence.
            ['AccessTokenService::get token sha256:2e6a931d428f'],
            ['text that is not UTF-8: ' . "\xC3\x28 \xFF\xFE"],
            // A fingerprint followed by what closes a sentence or a structure.
            ['AccessTokenService::get token=sha256:2e6a931d428f, client_id=client-abc'],
            ['introspected (token=sha256:2e6a931d428f).'],
            ['{"token":"sha256:2e6a931d428f"}'],
            // A credential's name followed by a word.
            ['the client secret is not set'],
            ['password authentication failed for user operator'],
            ['the cookie was not sent'],
            // A key that is not a credential.
            ['signing key mux-key-1 public_key=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA'],
        ];
    }

    #[DataProvider('textsWithNoSecret')]
    public function testTextWithNoSecretIsUnchanged(string $text): void
    {
        $this->assertSame($text, LogRedaction::redactSecrets($text));
    }

    public function testASecretInTextThatIsNotUtf8IsRedacted(): void
    {
        $redacted = LogRedaction::redactSecrets("\xC3\x28 ?access_token=" . self::TOKEN . " \xFF\xFE");

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringContainsString("\xFF\xFE", $redacted);
    }

    public function testTheHeadersOfARequestWrittenAsTextKeepNoCredential(): void
    {
        // Log::debug($request->headers->__toString()), as the bearer token middleware of the services writes them
        $basic = base64_encode('operator:' . self::TOKEN);
        $request = Request::create('https://api.example.com/api/v1/summits/all', 'GET', server: [
            'HTTP_AUTHORIZATION' => 'Basic ' . $basic,
            'PHP_AUTH_USER'      => 'operator',
            'PHP_AUTH_PW'        => self::TOKEN,
            'HTTP_COOKIE'        => 'openstackid_session=' . self::TOKEN . '; theme=dark',
            'HTTP_ACCEPT'        => 'application/json',
        ]);

        $redacted = LogRedaction::redactSecrets($request->headers->__toString());

        $this->assertSame([], self::leaks(self::TOKEN, $redacted), $redacted);
        $this->assertSame([], self::leaks($basic, $redacted), $redacted);
        $this->assertStringContainsString('application/json', $redacted);
        $this->assertStringContainsString('operator', $redacted);
    }

    public function testATextPcreGivesUpOnIsReplacedWhole(): void
    {
        // with the JIT or without it: a limit no text fits in
        $limit = ini_set('pcre.backtrack_limit', '1');
        try {
            $redacted = LogRedaction::redactSecrets('GET /x?access_token=' . self::TOKEN . ' answered 200');
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertSame(LogRedaction::REDACTED . ' (redaction failed: Backtrack limit exhausted)', $redacted);
    }

    public function testAnExceptionIsAccepted(): void
    {
        $error = new \RuntimeException('failed for url: https://idp/oauth2/introspection?token=' . self::TOKEN);

        $redacted = LogRedaction::redactSecrets($error);

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringContainsString('RuntimeException', $redacted);
    }

    public function testSeveralSecretsInOneTextAreAllRedacted(): void
    {
        $redacted = LogRedaction::redactSecrets(
            sprintf('a?access_token=%s&x=1 then b?token=%s', self::TOKEN, self::OTHER_TOKEN)
        );

        $this->assertStringNotContainsString(self::TOKEN, $redacted);
        $this->assertStringNotContainsString(self::OTHER_TOKEN, $redacted);
        $this->assertStringContainsString('x=1', $redacted);
    }

    // describe token info

    private const TOKEN_INFO = [
        'access_token'     => self::TOKEN,
        'client_id'        => 'client-abc',
        'application_type' => 'WEB_APPLICATION',
        'scope'            => 'stream/read stream/write',
        'expires_in'       => 3600,
        'user_id'          => 42,
        'user_email'       => 'operator@example.com',
        'user_first_name'  => 'Ada',
        'user_last_name'   => 'Lovelace',
        'user_groups'      => [['id' => 1, 'name' => 'Stream', 'slug' => 'stream']],
    ];

    public function testATokenInfoIsWhoIsCallingAndTheTokensFingerprintAndNothingElse(): void
    {
        // The whole line is pinned: a field added to it has to be added here, on purpose.
        $this->assertSame(
            'client_id=client-abc, application_type=WEB_APPLICATION, user_id=42, expires_in=3600, token='
            . LogRedaction::tokenFingerprint(self::TOKEN),
            LogRedaction::describeTokenInfo(self::TOKEN_INFO)
        );
    }

    public function testAFieldItDoesNotKnowIsLeftOut(): void
    {
        // Allow-list, not deny-list: a field the IDP adds later is not logged until someone decides it is safe.
        $description = LogRedaction::describeTokenInfo(self::TOKEN_INFO + ['new_secret_field' => 'leak-me']);

        $this->assertStringNotContainsString('leak-me', $description);
    }

    public function testARefusalKeepsItsStatusAndItsErrorCode(): void
    {
        $this->assertSame(
            'error_code=400, error=invalid_token',
            LogRedaction::describeTokenInfo(['error_code' => 400, 'error' => 'invalid_token', 'error_description' => 'token expired'])
        );
    }

    public function testTheIdpsDescriptionOfARefusalIsNeverLogged(): void
    {
        // OpenStackID writes the token into it: "Access token <token> is expired!".
        $description = LogRedaction::describeTokenInfo([
            'error_code'        => 400,
            'error'             => 'invalid_token',
            'error_description' => sprintf('Access token %s is expired!', self::TOKEN),
        ]);

        $this->assertSame([], self::leaks(self::TOKEN, $description));
    }

    public static function errorsThatAreNotACode(): array
    {
        return [
            'a token' => [self::TOKEN],
            'a sentence' => ['refused ' . self::TOKEN],
            'capital letters' => ['Invalid Token'],
            'too long' => [str_repeat('a', 41)],
            'not a text' => [['error' => self::TOKEN]],
        ];
    }

    #[DataProvider('errorsThatAreNotACode')]
    public function testAnErrorThatIsNotAShortCodeIsRedacted(mixed $error): void
    {
        $this->assertSame(
            'error_code=400, error=' . LogRedaction::REDACTED,
            LogRedaction::describeTokenInfo(['error_code' => 400, 'error' => $error])
        );
    }

    public function testAnAllowedFieldThatIsNotAScalarIsNamedByItsType(): void
    {
        $this->assertSame(
            'client_id=<array>, user_id=null',
            LogRedaction::describeTokenInfo(['client_id' => [self::TOKEN], 'user_id' => null])
        );
    }

    public static function valuesThatAreNotATokenInfo(): array
    {
        return [[null, 'null'], ['not an array', '<string>'], [7, '<int>']];
    }

    #[DataProvider('valuesThatAreNotATokenInfo')]
    public function testSomethingThatIsNotATokenInfoIsNamedByItsType(mixed $value, string $expected): void
    {
        $this->assertSame($expected, LogRedaction::describeTokenInfo($value));
    }
}
