<?php namespace Tests\Utils;

use Tests\TestCase;
use utils\PunnyCodeHelper;

final class PunnyCodeHelperTest extends TestCase
{
    public function testEncodesTheDomainToPunycode(): void
    {
        $this->assertSame('user@xn--mnchen-3ya.de', PunnyCodeHelper::encodeEmail('user@münchen.de'));
    }

    public function testDecodesThePunycodeDomain(): void
    {
        $this->assertSame('user@münchen.de', PunnyCodeHelper::decodeEmail('user@xn--mnchen-3ya.de'));
    }

    public function testLowercasesAndTrimsUnicodeWhitespace(): void
    {
        $this->assertSame('user@example.com', PunnyCodeHelper::encodeEmail("\u{00A0}User@Example.COM"));
    }

    public function testLeavesNonEmailsUntouched(): void
    {
        $this->assertNull(PunnyCodeHelper::encodeEmail(''));
        $this->assertNull(PunnyCodeHelper::encodeEmail(null));
        $this->assertSame('not-an-email', PunnyCodeHelper::encodeEmail('not-an-email'));
    }
}
