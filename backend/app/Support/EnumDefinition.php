<?php

namespace App\Support;

use InvalidArgumentException;

final class EnumDefinition
{
    /**
     * Parse the declared members from a MySQL/MariaDB ENUM column definition
     * such as "enum('customer','user','admin')".
     *
     * The parser is deliberately conservative: anything it cannot interpret
     * unambiguously is rejected instead of being silently ignored.
     *
     * @return list<string>
     */
    public static function members(string $definition): array
    {
        $definition = trim($definition);

        if (preg_match('/^enum\s*\(/i', $definition) !== 1) {
            throw new InvalidArgumentException('The column definition is not a MySQL/MariaDB ENUM definition.');
        }

        $open = strpos($definition, '(');
        $close = strrpos($definition, ')');

        if ($open === false || $close === false || $close < $open) {
            throw new InvalidArgumentException('The ENUM definition has unbalanced parentheses.');
        }

        if (trim(substr($definition, $close + 1)) !== '') {
            throw new InvalidArgumentException('The ENUM definition contains unsupported trailing content.');
        }

        $inner = substr($definition, $open + 1, $close - $open - 1);
        $length = strlen($inner);
        $members = [];
        $index = 0;

        while (true) {
            while ($index < $length && ctype_space($inner[$index])) {
                $index++;
            }

            if ($index >= $length) {
                break;
            }

            if ($inner[$index] !== "'") {
                throw new InvalidArgumentException('The ENUM definition contains an unexpected token.');
            }

            $value = '';
            $terminated = false;
            $index++;

            while ($index < $length) {
                $character = $inner[$index];

                if ($character === '\\') {
                    if ($index + 1 >= $length) {
                        throw new InvalidArgumentException('The ENUM definition ends with an incomplete escape sequence.');
                    }

                    $value .= $inner[$index + 1];
                    $index += 2;

                    continue;
                }

                if ($character === "'") {
                    if ($index + 1 < $length && $inner[$index + 1] === "'") {
                        $value .= "'";
                        $index += 2;

                        continue;
                    }

                    $index++;
                    $terminated = true;

                    break;
                }

                $value .= $character;
                $index++;
            }

            if (! $terminated) {
                throw new InvalidArgumentException('The ENUM definition contains an unterminated value.');
            }

            $members[] = $value;

            while ($index < $length && ctype_space($inner[$index])) {
                $index++;
            }

            if ($index >= $length) {
                break;
            }

            if ($inner[$index] !== ',') {
                throw new InvalidArgumentException('The ENUM definition contains an unexpected token after a value.');
            }

            $index++;

            $next = $index;

            while ($next < $length && ctype_space($inner[$next])) {
                $next++;
            }

            if ($next >= $length) {
                throw new InvalidArgumentException('The ENUM definition ends with a trailing comma.');
            }
        }

        if ($members === []) {
            throw new InvalidArgumentException('The ENUM definition does not declare any values.');
        }

        return $members;
    }
}
