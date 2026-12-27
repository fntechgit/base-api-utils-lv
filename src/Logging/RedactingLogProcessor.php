<?php namespace libs\utils;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Removes the credentials from every record of a log channel, whoever wrote the line: the
 * application, Laravel's exception handler or a library. See LogRedaction::redactSecrets().
 *
 * - The message is redacted.
 * - In the context and in the extra, a number, a bool and null are kept. A text is redacted. An
 *   array keeps its shape, each of its values redacted in turn. A value named after a credential
 *   (access_token, Authorization, client_secret) is replaced whole, unless it is a number, a
 *   bool, null or a fingerprint: a token on its own has no shape to find.
 * - An exception is replaced by a stand-in of the same class, with the same code, file, line,
 *   trace and chain, every message redacted and the arguments of the calls left out of the trace.
 *   The exception the application holds is left as it is.
 * - An object is replaced by what a formatter would write for it (its jsonSerialize(), its text,
 *   or its class and public properties), redacted. A date is kept.
 *
 * A record that cannot be redacted is never handed on as it was, and the failure never leaves
 * the logging call: the channel gets a line that says a record was withheld.
 */
class RedactingLogProcessor implements ProcessorInterface
{
    /**
     * Monolog's formatters stop at 9 levels, so nothing deeper is written anyway.
     */
    private const MAX_DEPTH = 9;

    /**
     * An exception chain is followed this far. A longer one is cut there, not read to its end.
     */
    private const MAX_CHAIN_LINKS = 100;

    /**
     * A value under a name that holds one of these is a credential, whatever it looks like.
     */
    private const CREDENTIAL_NAME = '/token|secret|password|passwd|api[_-]?key|authorization/i';

    private const FINGERPRINT = '/\Asha256:[0-9a-f]{12}\z/';

    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            return $this->redact($record);
        } catch (\Throwable $error) {
            // nothing of the record or of the error's own message: any of them may hold the credential
            return $record->with(
                message: sprintf('log record withheld: redaction failed (%s)', get_debug_type($error)),
                context: [],
                extra: [],
            );
        }
    }

    protected function redact(LogRecord $record): LogRecord
    {
        return $record->with(
            message: LogRedaction::redactSecrets($record->message),
            context: $this->redactArray($record->context, 0),
            extra: $this->redactArray($record->extra, 0),
        );
    }

    private function redactArray(array $values, int $depth): array
    {
        $redacted = [];
        foreach ($values as $name => $value) {
            $redacted[$name] = $this->redactValue($name, $value, $depth);
        }
        return $redacted;
    }

    private function redactValue(int|string $name, mixed $value, int $depth): mixed
    {
        if (is_null($value) || is_bool($value) || is_int($value) || is_float($value)) return $value;
        if (is_string($name) && preg_match(self::CREDENTIAL_NAME, $name) === 1) {
            return is_string($value) && preg_match(self::FINGERPRINT, $value) === 1 ? $value : LogRedaction::REDACTED;
        }
        if (is_string($value)) return LogRedaction::redactSecrets($value);
        if ($value instanceof \DateTimeInterface || $value instanceof \UnitEnum) return $value;
        if ($depth >= self::MAX_DEPTH) return LogRedaction::REDACTED;
        if (is_array($value)) return $this->redactArray($value, $depth + 1);
        if ($value instanceof \Throwable) return $this->standIn($value);
        if (is_object($value)) return $this->redactObject($name, $value, $depth);
        return $value; // a resource: formatters write its type
    }

    /**
     * What a Monolog formatter would write for the object, redacted. A value that cannot be read
     * costs its own text and not the record.
     */
    private function redactObject(int|string $name, object $value, int $depth): mixed
    {
        try {
            if ($value instanceof \JsonSerializable) return $this->redactValue($name, $value->jsonSerialize(), $depth + 1);
            if ($value instanceof \Stringable) return LogRedaction::redactSecrets((string)$value);
        } catch (\Throwable) {
            return sprintf('<%s: text not readable>', get_debug_type($value));
        }
        return [get_class($value) => $this->redactArray(get_object_vars($value), $depth + 1)];
    }

    /**
     * A stand-in for the exception: same class, code, file, line, trace and chain, every message
     * redacted. An array that describes the chain when PHP cannot build one of its classes
     * without its constructor.
     */
    private function standIn(\Throwable $error): \Throwable|array
    {
        $chain = [];
        for ($link = $error; !is_null($link) && count($chain) < self::MAX_CHAIN_LINKS && !in_array($link, $chain, true); $link = $link->getPrevious()) {
            $chain[] = $link;
        }
        $chain = array_reverse($chain);

        try {
            $stand_in = null;
            foreach ($chain as $link) $stand_in = self::rebuilt($link, $stand_in);
            return $stand_in;
        } catch (\ReflectionException) {
            $described = null;
            foreach ($chain as $link) $described = self::described($link, $described);
            return $described;
        }
    }

    private static function rebuilt(\Throwable $link, ?\Throwable $previous): \Throwable
    {
        $stand_in = (new \ReflectionClass($link))->newInstanceWithoutConstructor();
        $base = $link instanceof \Exception ? \Exception::class : \Error::class;
        $values = [
            'message'  => LogRedaction::redactSecrets($link->getMessage()),
            'code'     => $link->getCode(),
            'file'     => $link->getFile(),
            'line'     => $link->getLine(),
            // with zend.exception_ignore_args off, a frame holds the start of each argument
            'trace'    => array_map(static fn(array $frame): array => array_diff_key($frame, ['args' => true]), $link->getTrace()),
            'previous' => $previous,
        ];
        foreach ($values as $property => $value) {
            (new \ReflectionProperty($base, $property))->setValue($stand_in, $value);
        }
        return $stand_in;
    }

    private static function described(\Throwable $link, ?array $previous): array
    {
        $described = [
            'class'   => get_class($link),
            'message' => LogRedaction::redactSecrets($link->getMessage()),
            'code'    => $link->getCode(),
            'file'    => $link->getFile() . ':' . $link->getLine(),
        ];
        if (!is_null($previous)) $described['previous'] = $previous;
        return $described;
    }
}
