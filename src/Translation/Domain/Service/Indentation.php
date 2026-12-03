<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/** Models drop leading whitespace and join wrapped lines: give the output the layout of the source block back. */
final class Indentation
{
    public static function match(string $source, string $output): string
    {
        $output = self::perLine($source, $output);
        $missing = self::common($source) - self::common($output);
        if ($missing > 0) {
            $pad = str_repeat(' ', $missing);
            $output = implode("\n", array_map(
                static fn (string $line): string => '' === trim($line) || strlen($line) - strlen(ltrim($line)) >= self::common($source) ? $line : $pad.$line,
                explode("\n", $output),
            ));
        }

        // php/doc-* wrap prose around 80 columns; a wider source line raises the limit.
        return self::wrap($output, max(80, ...array_map(mb_strlen(...), explode("\n", $source))));
    }

    /**
     * Same line count and the same tag opening each line: the model kept the layout but lost some spaces
     * (`<simpara>` at 2, text at 2 instead of 3), each line gets its source line's indentation.
     */
    private static function perLine(string $source, string $output): string
    {
        [$from, $to] = [explode("\n", $source), explode("\n", $output)];
        $head = static fn (string $line): string => preg_match('#^\s*(</?[\w:-]+)#', $line, $m) ? $m[1] : '';
        if (\count($from) !== \count($to)) {
            return $output;
        }
        foreach ($from as $i => $line) {
            if ($head($line) !== $head($to[$i]) || ('' === trim($line)) !== ('' === trim($to[$i]))) {
                return $output;
            }
        }

        return implode("\n", array_map(
            static fn (string $line, string $out): string => '' === trim($out) ? $out : substr($line, 0, \strlen($line) - \strlen(ltrim($line))).ltrim($out),
            $from,
            $to,
        ));
    }

    /**
     * Re-wraps lines longer than the source's widest line, at spaces outside tags, keeping each line's indentation.
     * The overflow joins the next line when it continues the same sentence, so no orphan "o es" line is left behind.
     */
    private static function wrap(string $text, int $width): string
    {
        $lines = [];
        $input = explode("\n", $text);
        for ($n = 0, $count = \count($input); $n < $count; ++$n) {
            $line = $input[$n];
            if (mb_strlen($line) <= $width) {
                $lines[] = $line;
                continue;
            }
            $indent = substr($line, 0, strlen($line) - strlen(ltrim($line)));
            // Words = runs of non-space chars, a tag (with its attributes) never split.
            preg_match_all('/(?:<[^>]*>|[^\s<])+/u', $line, $words);
            if (implode(' ', $words[0]) !== preg_replace('/\s+/', ' ', trim($line))) {
                $lines[] = $line; // something the tokenizer would lose (stray `<`, odd spacing in a tag): leave as is

                continue;
            }
            $current = '';
            $broken = false;
            foreach ($words[0] as $word) {
                if ('' !== $current && mb_strlen($indent.$current.' '.$word) > $width) {
                    $lines[] = $indent.$current;
                    $broken = true;
                    $current = $word;
                } else {
                    $current = '' === $current ? $word : $current.' '.$word;
                }
            }
            $next = $input[$n + 1] ?? null;
            if (null !== $next && $broken && self::continues($indent, $next)) {
                // the overflow goes in front of the next line, which is wrapped in turn
                $input[$n + 1] = $indent.$current.' '.ltrim($next);
                continue;
            }
            $lines[] = $indent.$current;
        }

        return implode("\n", $lines);
    }

    /** Same indentation and starts with a word, an entity or an inline element: the same paragraph goes on. */
    private static function continues(string $indent, string $next): bool
    {
        return str_starts_with($next, $indent) && !\in_array($next[\strlen($indent)] ?? ' ', [' ', "\t"], true)
            && 1 === preg_match('#^\s*(?:[^<\s]|<(?:function|varname|constant|classname|exceptionname|interfacename|enumname|methodname|parameter|type|filename|code|literal|link|xref|emphasis|option|command|acronym|abbrev|property|replaceable|uri|modifier)[\s>])#', $next);
    }

    /** Smallest indentation of the non-blank lines. */
    private static function common(string $text): int
    {
        $indents = [];
        foreach (explode("\n", $text) as $line) {
            if ('' !== trim($line)) {
                $indents[] = \strlen($line) - \strlen(ltrim($line, ' '));
            }
        }

        return [] === $indents ? 0 : min($indents);
    }
}
