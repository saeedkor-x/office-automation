<?php

namespace Tests\Unit;

use App\Support\EnumDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnumDefinitionTest extends TestCase
{
    public function test_a_supported_legacy_definition_is_parsed(): void
    {
        $this->assertSame(
            ['customer', 'user', 'admin'],
            EnumDefinition::members("enum('customer', 'user', 'admin')")
        );
    }

    public function test_an_unsupported_declared_member_is_detected_even_when_unused(): void
    {
        $members = EnumDefinition::members("enum('customer', 'user', 'admin', 'guest')");

        $this->assertContains('guest', $members);
        $this->assertSame(['guest'], array_values(array_diff($members, ['customer', 'user', 'admin'])));
    }

    public function test_an_unsupported_declared_member_is_detected_in_any_position(): void
    {
        $members = EnumDefinition::members("enum('user', 'admin', 'guest')");

        $this->assertSame(['guest'], array_values(array_diff($members, ['customer', 'user', 'admin'])));
    }

    public function test_values_containing_commas_and_escaped_quotes_are_parsed_safely(): void
    {
        $this->assertSame(
            ['a,b', "it's", 'c\d'],
            EnumDefinition::members("enum('a,b', 'it''s', 'c\\\\d')")
        );
    }

    #[DataProvider('malformedDefinitions')]
    public function test_a_definition_that_cannot_be_parsed_safely_is_rejected(string $definition): void
    {
        $this->expectException(InvalidArgumentException::class);

        EnumDefinition::members($definition);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedDefinitions(): array
    {
        return [
            'not an enum' => ['varchar(45)'],
            'missing values' => ['enum()'],
            'unquoted value' => ['enum(user, admin)'],
            'unterminated value' => ["enum('user', 'admin)"],
            'trailing comma' => ["enum('user', 'admin',)"],
            'missing comma' => ["enum('user' 'admin')"],
            'trailing content' => ["enum('user', 'admin') unsigned"],
            'incomplete escape' => ["enum('user\\')"],
        ];
    }
}
