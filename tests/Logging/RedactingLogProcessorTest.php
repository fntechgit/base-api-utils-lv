<?php namespace Tests\Logging;

use Illuminate\Support\Facades\Log;
use libs\utils\LogRedaction;
use libs\utils\RedactingLogProcessor;
use libs\utils\RedactingLogTap;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The record cases of base-api-utils' tests/test_log_redaction.py, on a Monolog record, and the
 * processor at work in a Laravel log channel.
 */
final class RedactingLogProcessorTest extends TestCase
{
    private const TOKEN = 'tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv';
    private const OTHER_TOKEN = 'tok-FAKE-MnBvCxZlKjHgFdSaPoIuYtRe';

    private string $log_dir;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->log_dir = sys_get_temp_dir() . '/redacting-log-' . bin2hex(random_bytes(6));
        mkdir($this->log_dir);
        $app['config']->set('logging.channels.plain_file', [
            'driver' => 'single', 'path' => $this->log_dir . '/plain.log', 'level' => 'debug',
        ]);
        $app['config']->set('logging.channels.json_file', [
            'driver' => 'single', 'path' => $this->log_dir . '/json.log', 'level' => 'debug',
            'formatter' => JsonFormatter::class,
        ]);
        // as the services run it: one stack of two sinks, and the tap on the stack
        $app['config']->set('logging.channels.redacted', [
            'driver' => 'stack', 'channels' => ['plain_file', 'json_file'], 'tap' => [RedactingLogTap::class],
        ]);
        $app['config']->set('logging.channels.untouched', [
            'driver' => 'single', 'path' => $this->log_dir . '/untouched.log', 'level' => 'debug',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->log_dir . '/*') as $file) unlink($file);
        rmdir($this->log_dir);
        parent::tearDown();
    }

    private static function record(string $message = 'message', array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('2026-01-02 03:04:05'), 'app', Level::Warning, $message, $context, $extra);
    }

    private static function redact(LogRecord $record): LogRecord
    {
        return (new RedactingLogProcessor())($record);
    }

    /**
     * @return string[] the parts of the token found in $value, whatever its shape
     */
    private static function leaks(mixed $value): array
    {
        $text = is_string($value) ? $value : var_export($value, true);
        $found = [];
        for ($start = 0; $start <= strlen(self::TOKEN) - 6; $start++) {
            $part = substr(self::TOKEN, $start, 6);
            if (str_contains($text, $part)) $found[] = $part;
        }
        return $found;
    }

    /**
     * An exception that says how it is written as JSON, from what its constructor was given.
     */
    private static function problemWrittenAsJson(): \Throwable
    {
        return new class('refused ?access_token=' . self::TOKEN, ['client_secret' => self::TOKEN]) extends \RuntimeException implements \JsonSerializable {
            public function __construct(string $message, private readonly array $detail)
            {
                parent::__construct($message);
            }

            public function jsonSerialize(): array
            {
                return ['message' => $this->getMessage(), 'detail' => $this->detail];
            }
        };
    }

    private static function failWithATokenInTheMessageAndInItsCause(): \Throwable
    {
        try {
            try {
                throw new \RuntimeException('Max retries exceeded with url: /oauth2/token/introspection?token=' . self::TOKEN, 7);
            } catch (\RuntimeException $cause) {
                throw new \InvalidArgumentException('introspection failed for ?access_token=' . self::TOKEN, 3, $cause);
            }
        } catch (\InvalidArgumentException $error) {
            return $error;
        }
    }

    public function testTheMessageIsRedacted(): void
    {
        $redacted = self::redact(self::record('calling https://idp.example.org/introspection?token=' . self::TOKEN));

        $this->assertSame('calling https://idp.example.org/introspection?token=' . LogRedaction::REDACTED, $redacted->message);
    }

    public function testTheRestOfTheRecordIsKept(): void
    {
        $record = self::record('nothing to hide', ['status_code' => 405]);

        $redacted = self::redact($record);

        $this->assertSame($record->datetime, $redacted->datetime);
        $this->assertSame('app', $redacted->channel);
        $this->assertSame(Level::Warning, $redacted->level);
        $this->assertSame('nothing to hide', $redacted->message);
        $this->assertSame(['status_code' => 405], $redacted->context);
    }

    public function testATextInTheContextIsRedacted(): void
    {
        $redacted = self::redact(self::record(context: ['url' => '/api/v1/items?per_page=1&access_token=' . self::TOKEN]));

        $this->assertSame('/api/v1/items?per_page=1&access_token=' . LogRedaction::REDACTED, $redacted->context['url']);
    }

    public function testNumbersBoolsAndNullAreKeptAsTheyAre(): void
    {
        $context = ['status_code' => 405, 'retried' => true, 'ratio' => 0.5, 'user_id' => null];

        $this->assertSame($context, self::redact(self::record(context: $context))->context);
    }

    public function testAnArrayKeepsItsShapeAtEveryLevel(): void
    {
        $redacted = self::redact(self::record(context: [
            'scopes'  => ['read', 'token=' . self::TOKEN],
            'ids'     => [1, 2],
            'request' => ['method' => 'GET', 'query' => ['page' => 2, 'q' => 'x?access_token=' . self::TOKEN]],
        ]));

        $this->assertSame([
            'scopes'  => ['read', 'token=' . LogRedaction::REDACTED],
            'ids'     => [1, 2],
            'request' => ['method' => 'GET', 'query' => ['page' => 2, 'q' => 'x?access_token=' . LogRedaction::REDACTED]],
        ], $redacted->context);
    }

    public static function valuesUnderACredentialsName(): array
    {
        $object = new class {
            public function __toString(): string
            {
                return 'opaque value';
            }
        };
        return [
            'access_token'  => ['access_token', self::TOKEN],
            'client_secret' => ['client_secret', self::TOKEN],
            'api_key'       => ['api_key', self::TOKEN],
            'private_key'   => ['private_key', self::TOKEN],
            'accessToken'   => ['accessToken', self::TOKEN],
            'Authorization' => ['Authorization', 'Basic ' . self::TOKEN],
            'an object'     => ['service_token', $object],
            'a list'        => ['refresh_tokens', [self::TOKEN, self::OTHER_TOKEN]],
            'Cookie'        => ['Cookie', 'openstackid_session=' . self::TOKEN],
            // the way Symfony lists the headers of a request
            'cookie'        => ['cookie', ['openstackid_session=' . self::TOKEN]],
            'php-auth-pw'   => ['php-auth-pw', [self::TOKEN]],
        ];
    }

    #[DataProvider('valuesUnderACredentialsName')]
    public function testAValueNamedAfterACredentialIsReplacedWhole(string $name, mixed $value): void
    {
        // The name is what says it is one: a token on its own has no shape a pattern can find.
        $redacted = self::redact(self::record(context: [$name => $value, 'headers' => [$name => $value]]));

        $this->assertSame(LogRedaction::REDACTED, $redacted->context[$name]);
        $this->assertSame(LogRedaction::REDACTED, $redacted->context['headers'][$name]);
    }

    public function testUnderACredentialsNameANumberABoolNullAndAFingerprintAreKept(): void
    {
        $context = [
            'max_tokens'   => 100,
            'password_set' => true,
            'token'        => null,
            'access_token' => LogRedaction::tokenFingerprint(self::TOKEN),
        ];

        $this->assertSame($context, self::redact(self::record(context: $context))->context);
    }

    public function testWhatAnotherProcessorAddedIsRedacted(): void
    {
        $redacted = self::redact(self::record(extra: ['url' => '/api/v1/items?access_token=' . self::TOKEN, 'memory' => 12]));

        $this->assertSame(['url' => '/api/v1/items?access_token=' . LogRedaction::REDACTED, 'memory' => 12], $redacted->extra);
    }

    public function testAnObjectThatHasATextIsReplacedByItsRedactedText(): void
    {
        $request = new class {
            public function __toString(): string
            {
                return 'GET /api/v1/items?per_page=1&access_token=tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv';
            }
        };

        $redacted = self::redact(self::record(context: ['request' => $request]));

        $this->assertSame('GET /api/v1/items?per_page=1&access_token=' . LogRedaction::REDACTED, $redacted->context['request']);
    }

    public function testAnObjectThatSaysHowItIsWrittenAsJsonIsRedactedInThatShape(): void
    {
        $payload = new class implements \JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['id' => 7, 'client_secret' => 'tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv', 'url' => 'x?token=tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv'];
            }
        };

        $redacted = self::redact(self::record(context: ['payload' => $payload]));

        $this->assertSame(
            ['id' => 7, 'client_secret' => LogRedaction::REDACTED, 'url' => 'x?token=' . LogRedaction::REDACTED],
            $redacted->context['payload']
        );
    }

    public function testAnyOtherObjectIsReplacedByItsClassAndItsRedactedPublicProperties(): void
    {
        $command = new \stdClass();
        $command->id = 7;
        $command->password = self::TOKEN;

        $redacted = self::redact(self::record(context: ['command' => $command]));

        $this->assertSame(['stdClass' => ['id' => 7, 'password' => LogRedaction::REDACTED]], $redacted->context['command']);
        $this->assertSame(self::TOKEN, $command->password, 'the object the application holds is left as it is');
    }

    public function testADateIsKept(): void
    {
        $date = new \DateTimeImmutable('2026-01-02');

        $this->assertSame($date, self::redact(self::record(context: ['at' => $date]))->context['at']);
    }

    public function testAnObjectWhoseTextCannotBeReadCostsOnlyItself(): void
    {
        $broken = new class {
            public function __toString(): string
            {
                throw new \RuntimeException('no text for ?access_token=tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv');
            }
        };

        $redacted = self::redact(self::record('calling ?token=' . self::TOKEN, ['broken' => $broken, 'status_code' => 500]));

        $this->assertStringEndsWith(': text not readable>', $redacted->context['broken']);
        $this->assertSame([], self::leaks($redacted->context['broken']));
        $this->assertSame('calling ?token=' . LogRedaction::REDACTED, $redacted->message);
        $this->assertSame(500, $redacted->context['status_code']);
    }

    public function testAnArrayNestedTooDeepIsCut(): void
    {
        $deep = ['url' => '?access_token=' . self::TOKEN];
        for ($level = 0; $level < 40; $level++) $deep = ['next' => $deep];

        $redacted = self::redact(self::record(context: ['deep' => $deep]));

        $this->assertSame([], self::leaks($redacted->context));
    }

    public function testAnExceptionKeepsItsClassPlaceTraceAndCauseWithEveryMessageRedacted(): void
    {
        $error = self::failWithATokenInTheMessageAndInItsCause();

        $stand_in = self::redact(self::record(context: ['exception' => $error]))->context['exception'];

        $this->assertInstanceOf(\InvalidArgumentException::class, $stand_in);
        $this->assertNotSame($error, $stand_in);
        $this->assertSame('introspection failed for ?access_token=' . LogRedaction::REDACTED, $stand_in->getMessage());
        $this->assertSame([3, $error->getFile(), $error->getLine()], [$stand_in->getCode(), $stand_in->getFile(), $stand_in->getLine()]);
        $this->assertSame(
            array_map(fn(array $frame) => ($frame['class'] ?? '') . '::' . $frame['function'], $error->getTrace()),
            array_map(fn(array $frame) => ($frame['class'] ?? '') . '::' . $frame['function'], $stand_in->getTrace())
        );

        $cause = $stand_in->getPrevious();
        $this->assertInstanceOf(\RuntimeException::class, $cause);
        $this->assertSame('Max retries exceeded with url: /oauth2/token/introspection?token=' . LogRedaction::REDACTED, $cause->getMessage());
        $this->assertSame(7, $cause->getCode());
        $this->assertNull($cause->getPrevious());

        $this->assertSame([], self::leaks((string)$stand_in));
        $this->assertStringContainsString(self::TOKEN, $error->getMessage(), 'the exception the application holds is left as it is');
    }

    public function testTheArgumentsOfTheCallsAreLeftOutOfTheTrace(): void
    {
        // with zend.exception_ignore_args off, a frame holds the start of each argument: get('tok-FAKE-ZqXwV...')
        $error = (fn(string $token) => new \RuntimeException('refused'))(self::TOKEN);

        $stand_in = self::redact(self::record(context: ['exception' => $error]))->context['exception'];

        foreach ($stand_in->getTrace() as $frame) $this->assertArrayNotHasKey('args', $frame);
        $this->assertSame([], self::leaks($stand_in->getTraceAsString()));
    }

    public function testAnExceptionThatCannotBeBuiltAgainIsDescribedInItsPlace(): void
    {
        // a final class of PHP's own cannot be built without its constructor
        try {
            (new \Fiber(fn() => null))->resume();
            $this->fail('expected a FiberError');
        } catch (\FiberError $error) {
        }

        $described = self::redact(self::record(context: ['exception' => $error]))->context['exception'];

        $this->assertSame(\FiberError::class, $described['class']);
        $this->assertSame($error->getMessage(), $described['message']);
        $this->assertSame($error->getFile() . ':' . $error->getLine(), $described['file']);
    }

    public function testAnExceptionThatIsWrittenAsJsonIsDescribedInItsPlace(): void
    {
        // a formatter writes it through its jsonSerialize(), which reads what a stand-in built without its constructor does not have
        $error = self::problemWrittenAsJson();

        $described = self::redact(self::record(context: ['exception' => $error]))->context['exception'];

        $this->assertIsArray($described);
        $this->assertSame(get_class($error), $described['class']);
        $this->assertSame('refused ?access_token=' . LogRedaction::REDACTED, $described['message']);
        $this->assertSame([], self::leaks($described));
    }

    public function testAnExceptionCausedByOneThatIsWrittenAsJsonDoesNotBreakTheLoggingCall(): void
    {
        $error = new \LogicException('introspection failed for ?access_token=' . self::TOKEN, 0, self::problemWrittenAsJson());

        Log::channel('redacted')->error('failed', ['exception' => $error]);

        foreach (['/plain.log', '/json.log'] as $file) {
            $written = file_get_contents($this->log_dir . $file);
            $this->assertSame([], self::leaks($written));
            $this->assertStringContainsString('LogicException', $written);
            $this->assertStringContainsString('refused ?access_token=' . LogRedaction::REDACTED, $written);
        }
    }

    public function testAVeryLongChainOfExceptionsIsCutAtAHundredLinks(): void
    {
        $error = null;
        for ($link = 0; $link < 150; $link++) $error = new \RuntimeException('link ' . $link, 0, $error);

        $stand_in = self::redact(self::record(context: ['exception' => $error]))->context['exception'];

        $links = 0;
        for ($current = $stand_in; $current !== null; $current = $current->getPrevious()) $links++;
        $this->assertSame(100, $links);
        $this->assertSame('link 149', $stand_in->getMessage());
    }

    public function testARecordIsCutAfterTenThousandValues(): void
    {
        $redacted = self::redact(self::record('calling ?token=' . self::TOKEN, ['ids' => range(1, 20_000)], ['memory' => 12]));

        $too_large = 'record too large: only its first 10000 values are written';
        // the list is one value and its first 9999 numbers are the rest
        $this->assertSame(range(1, 9_999) + ['...' => $too_large], $redacted->context['ids']);
        $this->assertSame(['...' => $too_large], $redacted->extra);
        $this->assertSame('calling ?token=' . LogRedaction::REDACTED, $redacted->message);
    }

    public function testARecordOfTenThousandValuesIsWrittenWhole(): void
    {
        $context = ['ids' => range(1, 9_999)];

        $this->assertSame($context, self::redact(self::record(context: $context))->context);
    }

    /**
     * An object that writes to the log while it is read for the log, as the logger hands both records
     * to the same processor.
     */
    private static function logsWhenRead(RedactingLogProcessor $processor, array $nested_context): \JsonSerializable
    {
        return new class($processor, $nested_context) implements \JsonSerializable {
            public function __construct(private readonly RedactingLogProcessor $processor, private readonly array $nested_context)
            {
            }

            public function jsonSerialize(): array
            {
                $nested = new LogRecord(new \DateTimeImmutable('2026-01-02 03:04:05'), 'app', Level::Debug, 'nested', $this->nested_context);
                ($this->processor)($nested);
                return ['id' => 7];
            }
        };
    }

    public function testALogCallMadeWhileAValueIsReadTakesNothingFromTheRecord(): void
    {
        $processor = new RedactingLogProcessor();
        $context = ['read' => self::logsWhenRead($processor, ['ids' => range(1, 9_999)]), 'status_code' => 200, 'other' => 'kept'];

        $redacted = $processor(self::record(context: $context));

        $this->assertSame(['read' => ['id' => 7], 'status_code' => 200, 'other' => 'kept'], $redacted->context);
    }

    public function testALogCallMadeWhileAValueIsReadGivesTheRecordNoMoreValues(): void
    {
        $processor = new RedactingLogProcessor();
        $context = ['ids' => range(1, 6_000), 'read' => self::logsWhenRead($processor, ['a' => 1]), 'more' => range(1, 6_000)];

        $redacted = $processor(self::record(context: $context));

        $this->assertSame('record too large: only its first 10000 values are written', $redacted->context['more']['...'] ?? null);
    }

    public function testObjectsThatHoldEachOtherAreCutAndNotFollowedForEver(): void
    {
        // public properties that lead back to the object: every path through them is another copy
        $parent = new \stdClass();
        $parent->children = [];
        for ($child = 0; $child < 60; $child++) {
            $node = new \stdClass();
            $node->parent = $parent;
            $node->siblings = &$parent->children;
            $node->url = '?access_token=' . self::TOKEN;
            $parent->children[] = $node;
        }

        $started = hrtime(true);
        $redacted = self::redact(self::record(context: ['graph' => $parent]));

        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        $written = var_export($redacted->context, true);
        $this->assertSame([], self::leaks($written));
        $this->assertStringContainsString('record too large', $written);
    }

    public function testARecordThatCannotBeRedactedIsWithheld(): void
    {
        $processor = new class extends RedactingLogProcessor {
            protected function redact(LogRecord $record): LogRecord
            {
                throw new \RuntimeException('no copy of a record that holds ?access_token=tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv');
            }
        };
        $record = self::record('calling ?access_token=' . self::TOKEN, ['url' => '?token=' . self::TOKEN], ['token' => self::TOKEN]);

        $withheld = $processor($record);

        $this->assertSame('log record withheld: redaction failed (RuntimeException)', $withheld->message);
        $this->assertSame([$record->datetime, 'app', Level::Warning], [$withheld->datetime, $withheld->channel, $withheld->level]);
        $this->assertSame([[], []], [$withheld->context, $withheld->extra]);
    }

    public function testEverySinkOfATappedChannelGetsTheRedactedLine(): void
    {
        $error = self::failWithATokenInTheMessageAndInItsCause();

        // the three ways the services write a line: a text, a text with a context, an exception as the message
        Log::channel('redacted')->debug('AccessTokenService::get token ' . self::TOKEN);
        Log::channel('redacted')->warning('GET /api/v1/items?access_token=' . self::TOKEN . ' answered 412', [
            'headers'   => ['Authorization' => 'Bearer ' . self::TOKEN, 'Accept' => 'application/json'],
            'exception' => $error,
        ]);
        Log::channel('redacted')->error($error);
        Log::channel('untouched')->debug('AccessTokenService::get token ' . self::TOKEN);

        $plain = file_get_contents($this->log_dir . '/plain.log');
        $json  = file_get_contents($this->log_dir . '/json.log');

        foreach ([$plain, $json] as $written) {
            $this->assertSame([], self::leaks($written));
            $this->assertStringContainsString('AccessTokenService::get token ' . LogRedaction::REDACTED, $written);
            $this->assertStringContainsString('access_token=' . LogRedaction::REDACTED . ' answered 412', $written);
            $this->assertStringContainsString('InvalidArgumentException', $written);
            $this->assertStringContainsString('application/json', $written);
        }
        // the check can tell: a channel with no tap writes the token
        $this->assertStringContainsString(self::TOKEN, file_get_contents($this->log_dir . '/untouched.log'));
    }

    public function testAChannelOfTheStackAskedForByNameIsAnotherLoggerWithNoTap(): void
    {
        // the tap is on the stack: its channels need one of their own to be used by name
        Log::channel('plain_file')->debug('AccessTokenService::get token ' . self::TOKEN);

        $this->assertStringContainsString(self::TOKEN, file_get_contents($this->log_dir . '/plain.log'));
    }

    public function testWhatAProcessorAddedAfterTheTapWritesIsRedactedToo(): void
    {
        // Monolog runs the processor added last first, so the redaction, put under it, still runs after it
        Log::channel('redacted')->getLogger()->pushProcessor(
            fn(LogRecord $record): LogRecord => $record->with(extra: ['url' => '/api/v1/items?access_token=' . self::TOKEN])
        );

        Log::channel('redacted')->debug('a request');

        $this->assertSame([], self::leaks(file_get_contents($this->log_dir . '/plain.log')));
        $this->assertStringContainsString(
            'access_token=' . LogRedaction::REDACTED,
            file_get_contents($this->log_dir . '/json.log')
        );
    }

    public function testAProcessorTheChannelAlreadyHadStillRunsBeforeTheRedaction(): void
    {
        $monolog = Log::channel('untouched')->getLogger();
        $monolog->pushProcessor(
            fn(LogRecord $record): LogRecord => $record->with(extra: ['url' => '/api/v1/items?access_token=' . self::TOKEN])
        );

        (new RedactingLogTap())(Log::channel('untouched'));
        Log::channel('untouched')->debug('a request');

        // the last of the list is the one Monolog runs last
        $processors = $monolog->getProcessors();
        $this->assertInstanceOf(RedactingLogProcessor::class, end($processors));
        $this->assertSame([], self::leaks(file_get_contents($this->log_dir . '/untouched.log')));
    }
}
