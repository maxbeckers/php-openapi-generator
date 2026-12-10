<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyNaming;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

class NamingStrategyTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Property naming
    // -------------------------------------------------------------------------

    public function testPropertyNamingCamelCase(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        self::assertSame('firstName', $naming->propertyName('first_name'));
        self::assertSame('firstName', $naming->propertyName('firstName'));
        self::assertSame('firstName', $naming->propertyName('FirstName'));
        self::assertSame('myProp', $naming->propertyName('my-prop'));
    }

    public function testPropertyNamingSnakeCase(): void
    {
        $naming = $this->makeNaming(PropertyNaming::SnakeCase);

        self::assertSame('first_name', $naming->propertyName('firstName'));
        self::assertSame('first_name', $naming->propertyName('FirstName'));
        // Already snake_case stays
        self::assertSame('first_name', $naming->propertyName('first_name'));
    }

    public function testPropertyNamingSnakeCaseOnAcronym(): void
    {
        $naming = $this->makeNaming(PropertyNaming::SnakeCase);

        // "XMLParser" → "xml_parser"
        self::assertSame('xml_parser', $naming->propertyName('XMLParser'));
        // "getHTTPSUrl" → "get_https_url"
        self::assertSame('get_https_url', $naming->propertyName('getHTTPSUrl'));
    }

    public function testPropertyNamingOriginal(): void
    {
        $naming = $this->makeNaming(PropertyNaming::Original);

        self::assertSame('firstName', $naming->propertyName('firstName'));
        self::assertSame('first_name', $naming->propertyName('first_name'));
        self::assertSame('my_prop', $naming->propertyName('my-prop'));
    }

    public function testPropertyNamingReservedWordEscaped(): void
    {
        $naming = $this->makeNaming(PropertyNaming::Original);

        self::assertSame('class_', $naming->propertyName('class'));
        self::assertSame('list_', $naming->propertyName('list'));
        self::assertSame('match_', $naming->propertyName('match'));
    }

    public function testCollisionDisambiguationIsOrderIndependentAndAvoidsGeneratedNames(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        $generatedCandidate = 'Generated__' . substr(hash('sha256', 'first'), 0, 8);
        $candidates = [
            'first' => 'Generated',
            'second' => 'Generated',
            'already-generated' => $generatedCandidate,
        ];

        $resolved = $naming->makeUniqueNames($candidates, true);
        $reversed = $naming->makeUniqueNames(array_reverse($candidates, true), true);
        ksort($resolved);
        ksort($reversed);

        self::assertSame($resolved, $reversed);
        self::assertCount(3, array_unique(array_map('strtolower', $resolved)));
    }

    public function testApiGroupNameCollisionsAreResolvedWithoutChangingUniqueNames(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        $tags = ['Widgets', 'segmenting contacts', 'Segmenting Contacts'];
        $resolved = $naming->apiGroupNames($tags);
        $reversed = $naming->apiGroupNames(array_reverse($tags));
        ksort($resolved);
        ksort($reversed);

        self::assertSame($resolved, $reversed);
        self::assertSame('WidgetsApi', $resolved['Widgets']);
        self::assertNotSame($resolved['segmenting contacts'], $resolved['Segmenting Contacts']);
        self::assertCount(3, array_unique(array_map('strtolower', $resolved)));
    }

    public function testPropertyCollisionNamesAreStableForEveryNamingMode(): void
    {
        foreach (PropertyNaming::cases() as $mode) {
            $naming = $this->makeNaming($mode);
            $wireNames = ['+1', '-1', 'class', 'class_', 'this', 'this_', 'unchanged'];
            $resolved = $naming->propertyNames($wireNames);
            $reversed = $naming->propertyNames(array_reverse($wireNames));
            ksort($resolved);
            ksort($reversed);
            self::assertSame($resolved, $reversed);
            self::assertCount(count($wireNames), array_unique($resolved));
            self::assertSame('unchanged', $resolved['unchanged']);
            self::assertNotContains('this', $resolved);
        }
    }

    public function testReservedTypeNamesAreEscapedBeforeDisambiguation(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        self::assertSame('String_', $naming->className('string'));
        self::assertSame('Self_', $naming->enumName('self'));
        self::assertSame('ObjectInterface', $naming->interfaceName('object'));
        self::assertSame('this_', $naming->propertyName('this'));
    }

    public function testReadableCollisionNamesFollowPropertyCasing(): void
    {
        $names = ['+1', '-1', 'record-id', 'record_id', 'class', 'class_'];
        $camel = $this->makeNaming(PropertyNaming::CamelCase)->propertyNames($names);
        self::assertSame('plus1', $camel['+1']);
        self::assertSame('minus1', $camel['-1']);
        self::assertSame('recordIdHyphenated', $camel['record-id']);
        self::assertSame('recordIdUnderscored', $camel['record_id']);
        self::assertSame('classReserved', $camel['class']);
        self::assertSame('classUnderscored', $camel['class_']);
        $snake = $this->makeNaming(PropertyNaming::SnakeCase)->propertyNames(['record-id', 'record_id']);
        self::assertSame('record_id_hyphenated', $snake['record-id']);
        self::assertSame('record_id_underscored', $snake['record_id']);
    }

    public function testReadableAlternativesDoNotRenameAnExistingOrdinaryName(): void
    {
        $names = $this->makeNaming(PropertyNaming::CamelCase)->propertyNames(['+1', '-1', 'plus1', 'record-id', 'record_id', 'recordIdHyphenated']);
        self::assertSame('plus1', $names['plus1']);
        self::assertSame('recordIdHyphenated', $names['recordIdHyphenated']);
        self::assertCount(count($names), array_unique($names));
    }

    public function testHashesAreUsedOnlyAfterReadableAlternativesAreExhausted(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        $names = $naming->propertyNames(['!!!', '???']);
        self::assertSame('bangBangBang', $names['!!!']);
        self::assertSame('questionQuestionQuestion', $names['???']);
        $names = $naming->propertyNames([':', ';']);
        self::assertSame('value__' . substr(hash('sha256', ':'), 0, 8), $names[':']);
        self::assertSame('value__' . substr(hash('sha256', ';'), 0, 8), $names[';']);
    }

    public function testExactOverridesHavePriorityOverAutomaticNames(): void
    {
        $names = $this->makeNaming(PropertyNaming::CamelCase)->propertyNames(
            ['record-id', 'record_id', 'externalRecordId'],
            ['record-id' => 'externalRecordId', 'record_id' => 'databaseRecordId'],
        );
        self::assertSame('externalRecordId', $names['record-id']);
        self::assertSame('databaseRecordId', $names['record_id']);
        self::assertNotSame('externalRecordId', $names['externalRecordId']);
    }

    public function testConflictingOverridesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting x-php-name');
        $this->makeNaming(PropertyNaming::CamelCase)->propertyNames(['a', 'b'], ['a' => 'same', 'b' => 'same']);
    }

    #[DataProvider('invalidOverrides')]
    public function testInvalidOverrideIsRejected(mixed $name, bool $className): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->makeNaming(PropertyNaming::CamelCase)->validateOverride($name, $className);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function invalidOverrides(): iterable
    {
        yield 'punctuation' => ['not-a-php-name', false];
        yield 'empty' => ['', false];
        yield 'wrong type' => [42, false];
        yield 'null' => [null, true];
        yield 'this property' => ['this', false];
        yield 'reserved keyword' => ['class', true];
        yield 'reserved type' => ['string', true];
        yield 'magic constant' => ['__CLASS__', true];
        yield 'property magic constant' => ['__PROPERTY__', true];
        yield 'compiler halt' => ['__halt_compiler', true];
    }

    public function testCaseOnlyClassCollisionsUseReadableNames(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        $names = $naming->makeUniqueNames(['User' => 'User', 'user' => 'User', 'USER' => 'USER'], true);
        self::assertSame('UserMixedCase', $names['User']);
        self::assertSame('UserLowercase', $names['user']);
        self::assertSame('USERUppercase', $names['USER']);
    }

    public function testHashFallbackExtendsWhenTheShortHashIsAlreadyOccupied(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);
        $hash = hash('sha256', ':');
        $existing = 'Value__' . substr($hash, 0, 8);
        $names = $naming->makeUniqueNames([':' => 'Value', ';' => 'Value', 'existing' => $existing], true);
        self::assertSame($existing, $names['existing']);
        self::assertSame('Value__' . substr($hash, 0, 16), $names[':']);
    }

    public function testPunctuationUnicodeAndEmptyNamesStayValidAndUnique(): void
    {
        foreach (PropertyNaming::cases() as $mode) {
            $names = $this->makeNaming($mode)->propertyNames(['', ':', ';', "\xc3\xa9", "\xc3\xb6", 'a-b', 'a--b', 'a_b', '123']);
            self::assertCount(count($names), array_unique($names));
            foreach ($names as $name) {
                self::assertMatchesRegularExpression('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name);
            }
        }
    }

    public function testSymbolClassAlternativesPreserveConfiguredEnumSuffix(): void
    {
        $config = new GeneratorConfig();
        $config->classPrefix = 'Api';
        $config->classSuffix = 'Dto';
        $config->enumSuffix = 'Enum';
        $naming = new NamingStrategy($config);
        $names = $naming->makeUniqueNames(['+1' => $naming->enumName('+1'), '-1' => $naming->enumName('-1')], true);
        self::assertSame(['ApiPlus1Enum', 'ApiMinus1Enum'], array_values($names));
    }

    // -------------------------------------------------------------------------
    // Class / enum / interface naming
    // -------------------------------------------------------------------------

    public function testClassNameWithSuffix(): void
    {
        $config = new GeneratorConfig();
        $config->classSuffix = 'Dto';
        $naming = new NamingStrategy($config);

        self::assertSame('PetDto', $naming->className('Pet'));
        self::assertSame('NewPetDto', $naming->className('NewPet'));
    }

    public function testClassNameWithPrefix(): void
    {
        $config = new GeneratorConfig();
        $config->classPrefix = 'Api';
        $naming = new NamingStrategy($config);

        self::assertSame('ApiPet', $naming->className('Pet'));
    }

    public function testEnumNameUsesSeparateSuffix(): void
    {
        $config = new GeneratorConfig();
        $config->classSuffix = 'Dto';
        $config->enumSuffix = 'Enum';
        $naming = new NamingStrategy($config);

        // classSuffix not applied to enums
        self::assertSame('PetStatusEnum', $naming->enumName('PetStatus'));
        // interfaceSuffix applied to interfaces
        self::assertSame('PetInterface', $naming->interfaceName('Pet'));
    }

    public function testEnumCaseNamePascalCase(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        self::assertSame('Available', $naming->enumCaseName('available'));
        self::assertSame('PendingReview', $naming->enumCaseName('pending_review'));
        self::assertSame('Value404', $naming->enumCaseName('404'));
    }

    public function testEnumCaseNameNumericIntGetsValuePrefix(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        self::assertSame('Value1', $naming->enumCaseName('1'));
        self::assertSame('Value2', $naming->enumCaseName('2'));
        self::assertSame('Value100', $naming->enumCaseName('100'));
    }

    public function testEnumCaseNameReservedWordEscaped(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        // 'default' is a reserved word; should get suffix
        self::assertSame('Default_', $naming->enumCaseName('default'));
    }

    public function testClassNameReservedWordEscaped(): void
    {
        $config = new GeneratorConfig();
        $naming = new NamingStrategy($config);

        // Schema named "Class" → className produces "Class" which is reserved
        self::assertSame('Class_', $naming->className('class'));
    }

    public function testLeadingDigitsArePrefixedToCreateValidPhpIdentifiers(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        self::assertSame('Schema9Events', $naming->className('9-events'));
        self::assertSame('value9Code', $naming->propertyName('9-code'));
    }

    public function testInterfaceNameUsesSeparateSuffix(): void
    {
        $config = new GeneratorConfig();
        $config->classSuffix = 'Dto';
        $config->interfaceSuffix = 'Interface';
        $naming = new NamingStrategy($config);

        self::assertSame('AnimalInterface', $naming->interfaceName('Animal'));
        // classSuffix not applied to interfaces
        self::assertNotSame('AnimalDto', $naming->interfaceName('Animal'));
    }

    public function testInlineClassNameDerived(): void
    {
        $naming = $this->makeNaming(PropertyNaming::CamelCase);

        self::assertSame('PetAddress', $naming->inlineClassName('Pet', 'address'));
        self::assertSame('OrderShippingInfo', $naming->inlineClassName('Order', 'shipping_info'));
    }

    // -------------------------------------------------------------------------
    // Helper
    // -------------------------------------------------------------------------

    private function makeNaming(PropertyNaming $naming): NamingStrategy
    {
        $config = new GeneratorConfig();
        $config->propertyNaming = $naming;

        return new NamingStrategy($config);
    }
}
