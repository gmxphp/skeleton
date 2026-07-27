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

namespace ProjectStandard\Sniffs\Arrays;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;

/**
 * Forbids comparisons with an empty array literal:
 *   $x !== [], $x === [], [] != $x, $x === array(), etc.
 * Use empty($x), $x === null checks or count($x) instead.
 */
class DisallowEmptyArrayComparisonSniff implements Sniff
{
    public function register(): array
    {
        return [
            T_IS_IDENTICAL,
            T_IS_NOT_IDENTICAL,
            T_IS_EQUAL,
            T_IS_NOT_EQUAL,
        ];
    }

    public function process(File $phpcsFile, $stackPtr): void
    {
        if (
            $this->isEmptyArrayAfter($phpcsFile, $stackPtr)
            || $this->isEmptyArrayBefore($phpcsFile, $stackPtr)
        ) {
            $phpcsFile->addError(
                'Comparison with an empty array literal is forbidden; use a boolean array check.',
                $stackPtr,
                'Found'
            );
        }
    }

    private function isEmptyArrayAfter(File $phpcsFile, int $stackPtr): bool
    {
        $tokens = $phpcsFile->getTokens();
        $next   = $phpcsFile->findNext(Tokens::$emptyTokens, $stackPtr + 1, null, true);

        if ($next === false) {
            return false;
        }

        // Short syntax: []
        if ($tokens[$next]['code'] === T_OPEN_SHORT_ARRAY) {
            $closer = $tokens[$next]['bracket_closer'];
            return $phpcsFile->findNext(Tokens::$emptyTokens, $next + 1, $closer, true) === false;
        }

        // Long syntax: array()
        if ($tokens[$next]['code'] === T_ARRAY) {
            $opener = $tokens[$next]['parenthesis_opener'];
            $closer = $tokens[$next]['parenthesis_closer'];
            return $phpcsFile->findNext(Tokens::$emptyTokens, $opener + 1, $closer, true) === false;
        }

        return false;
    }

    private function isEmptyArrayBefore(File $phpcsFile, int $stackPtr): bool
    {
        $tokens = $phpcsFile->getTokens();
        $prev   = $phpcsFile->findPrevious(Tokens::$emptyTokens, $stackPtr - 1, null, true);

        if ($prev === false) {
            return false;
        }

        // Short syntax: []
        if ($tokens[$prev]['code'] === T_CLOSE_SHORT_ARRAY) {
            $opener = $tokens[$prev]['bracket_opener'];
            return $phpcsFile->findNext(Tokens::$emptyTokens, $opener + 1, $prev, true) === false;
        }

        // Long syntax: array()
        if (
            $tokens[$prev]['code'] === T_CLOSE_PARENTHESIS
            && isset($tokens[$prev]['parenthesis_owner'])
            && $tokens[$tokens[$prev]['parenthesis_owner']]['code'] === T_ARRAY
        ) {
            $opener = $tokens[$prev]['parenthesis_opener'];
            return $phpcsFile->findNext(Tokens::$emptyTokens, $opener + 1, $prev, true) === false;
        }

        return false;
    }
}
