<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\PhpIdentifier;
use PHPUnit\Framework\TestCase;

final class PhpIdentifierTest extends TestCase
{
    public function testAcceptsPhpIdentifiers(): void
    {
        self::assertTrue(PhpIdentifier::isValid('petId'));
        self::assertTrue(PhpIdentifier::isValid('_private2'));
    }

    public function testRejectsInvalidNamesAndNonStrings(): void
    {
        self::assertFalse(PhpIdentifier::isValid('2fa'));
        self::assertFalse(PhpIdentifier::isValid('pet-id'));
        self::assertFalse(PhpIdentifier::isValid("pet\n"));
        self::assertFalse(PhpIdentifier::isValid(''));
        self::assertFalse(PhpIdentifier::isValid(42));
        self::assertFalse(PhpIdentifier::isValid(null));
    }
}
