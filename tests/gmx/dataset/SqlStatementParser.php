<?php
/**
 * Copyright (C) 2026 Grand Media LLC. All rights reserved.
 *
 * This document is property of Grand Media LLC.
 * It is a considered confidential and proprietary.
 *
 * This document may not be reproduced or transmitted in any form,
 * in whole or in part, without the express written permission of
 * Grand Media LLC.
 */


declare(strict_types=1);

namespace tests\gmx\dataset;

use RuntimeException;

/**
 * Splits SQL while ignoring delimiters in quoted values and comments.
 */
final class SqlStatementParser
{
    private const QUOTED_TOKENS = <<<'REGEX'
(?:
    '(?:\\.|''|[^'\\])*'
    | "(?:\\.|""|[^"\\])*"
    | `(?:``|[^`])*`
)
REGEX;

    /**
     * @return list<string>
     */
    public function split(string $sql): array
    {
        $sql = $this->stripComments($sql);
        $parts = preg_split($this->delimiterPattern(), $sql);

        if ($parts === false) {
            throw new RuntimeException('Unable to parse SQL statements');
        }

        $statements = [];

        foreach ($parts as $part) {
            $statement = trim($part);

            if ($statement !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    private function stripComments(string $sql): string
    {
        $sqlWithoutComments = preg_replace(
            $this->commentPattern(),
            ' ',
            $sql
        );

        if ($sqlWithoutComments === null) {
            throw new RuntimeException('Unable to parse SQL comments');
        }

        return $sqlWithoutComments;
    }

    private function commentPattern(): string
    {
        return '~' . self::QUOTED_TOKENS . '(*SKIP)(*F)'
            . '|--(?=[\\x00-\\x20])[^\\r\\n]*(?:\\r?\\n|\\z)'
            . '|\\#[^\\r\\n]*(?:\\r?\\n|\\z)'
            . '|/\\*.*?\\*/~sx';
    }

    private function delimiterPattern(): string
    {
        return '~' . self::QUOTED_TOKENS . '(*SKIP)(*F)|;~sx';
    }
}
