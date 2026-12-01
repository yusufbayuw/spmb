<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

class ReRegistrationPdf
{
    /**
     * Render the supported rich-text subset without executing HTML or fetching assets.
     */
    public function render(string $title, string $html): string
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML('<html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $blocks = [[
            'runs' => [['text' => $title, 'bold' => true, 'italic' => false]],
            'size' => 16,
            'indent' => 0,
            'gap' => 18,
        ]];

        foreach ($document->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $node) {
            $this->blocks($node, $blocks);
        }

        $pages = [];
        $commands = [];
        $y = 786.0;

        foreach ($blocks as $block) {
            foreach ($this->lines($block['runs'], $block['size'], 483 - $block['indent']) as $line) {
                $lineHeight = $block['size'] * 1.45;

                if ($y - $lineHeight < 55) {
                    $pages[] = $commands;
                    $commands = [];
                    $y = 786.0;
                }

                $commands[] = sprintf('BT 1 0 0 1 %d %.2F Tm', 56 + $block['indent'], $y);

                foreach ($line as $run) {
                    $font = $run['bold'] ? ($run['italic'] ? 'F4' : 'F2') : ($run['italic'] ? 'F3' : 'F1');
                    $commands[] = sprintf(
                        '/%s %d Tf (%s) Tj',
                        $font,
                        $block['size'],
                        $this->escape($run['text']),
                    );
                }

                $commands[] = 'ET';
                $y -= $lineHeight;
            }

            $y -= $block['gap'];
        }

        $pages[] = $commands;

        return $this->assemble($pages);
    }

    /**
     * @param  array<int, array{runs: array<int, array{text: string, bold: bool, italic: bool}>, size: int, indent: int, gap: int}>  $blocks
     */
    private function blocks(DOMNode $node, array &$blocks, int $indent = 0): void
    {
        if ($node instanceof DOMText) {
            if (trim($node->textContent) !== '') {
                $blocks[] = ['runs' => [['text' => $node->textContent, 'bold' => false, 'italic' => false]], 'size' => 11, 'indent' => $indent, 'gap' => 8];
            }

            return;
        }

        if (! $node instanceof DOMElement) {
            return;
        }

        $tag = strtolower($node->tagName);

        if (in_array($tag, ['ul', 'ol'], true)) {
            foreach ($node->childNodes as $child) {
                $this->blocks($child, $blocks, $indent + 16);
            }

            return;
        }

        $size = match ($tag) {
            'h2' => 15,
            'h3' => 13,
            default => 11,
        };
        $runs = [];

        if ($tag === 'li') {
            $prefix = '• ';

            if ($node->parentNode?->nodeName === 'ol') {
                $number = 1;

                for ($sibling = $node->previousSibling; $sibling; $sibling = $sibling->previousSibling) {
                    if ($sibling instanceof DOMElement && $sibling->tagName === 'li') {
                        $number++;
                    }
                }

                $prefix = $number.'. ';
            }

            $runs[] = ['text' => $prefix, 'bold' => false, 'italic' => false];
        }

        $this->inlineRuns($node, $runs, in_array($tag, ['h2', 'h3', 'strong', 'b'], true), in_array($tag, ['blockquote', 'em', 'i'], true));
        $blocks[] = ['runs' => $runs, 'size' => $size, 'indent' => $indent, 'gap' => $tag === 'li' ? 4 : 8];

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->tagName, ['ul', 'ol'], true)) {
                $this->blocks($child, $blocks, $indent);
            }
        }
    }

    /**
     * @param  array<int, array{text: string, bold: bool, italic: bool}>  $runs
     */
    private function inlineRuns(DOMNode $node, array &$runs, bool $bold, bool $italic): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $runs[] = ['text' => $child->textContent, 'bold' => $bold, 'italic' => $italic];
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);

                if ($tag === 'br') {
                    $runs[] = ['text' => "\n", 'bold' => $bold, 'italic' => $italic];
                } elseif (! in_array($tag, ['ul', 'ol'], true)) {
                    $this->inlineRuns($child, $runs, $bold || in_array($tag, ['b', 'strong'], true), $italic || in_array($tag, ['i', 'em'], true));
                }
            }
        }
    }

    /**
     * @param  array<int, array{text: string, bold: bool, italic: bool}>  $runs
     * @return array<int, array<int, array{text: string, bold: bool, italic: bool}>>
     */
    private function lines(array $runs, int $size, int $maxWidth): array
    {
        $lines = [];
        $line = [];
        $width = 0.0;

        foreach ($runs as $run) {
            $text = str_replace(["\r\n", "\r", "\t", "\u{00A0}"], ["\n", "\n", ' ', ' '], $run['text']);

            foreach (preg_split('/(\n| +)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if ($word === "\n") {
                    $lines[] = $line;
                    $line = [];
                    $width = 0.0;

                    continue;
                }

                if ($width + $this->width($word, $size) > $maxWidth && $line !== []) {
                    $lines[] = $line;
                    $line = [];
                    $width = 0.0;
                }

                if (trim($word) === '' && $line === []) {
                    continue;
                }

                $parts = [];
                $part = '';

                foreach (mb_str_split($word) as $character) {
                    if ($part !== '' && $this->width($part.$character, $size) > $maxWidth) {
                        $parts[] = $part;
                        $part = '';
                    }

                    $part .= $character;
                }

                $parts[] = $part;

                foreach ($parts as $index => $part) {
                    if ($index > 0) {
                        $lines[] = $line;
                        $line = [];
                        $width = 0.0;
                    }

                    $line[] = ['text' => $part, 'bold' => $run['bold'], 'italic' => $run['italic']];
                    $width += $this->width($part, $size);
                }
            }
        }

        $lines[] = $line;

        return $lines;
    }

    private function width(string $text, int $size): float
    {
        $width = 0.0;

        foreach (mb_str_split($text) as $character) {
            $width += match (true) {
                $character === ' ' => 0.278,
                str_contains("ilI.,:;!'|", $character) => 0.28,
                str_contains('MWmw@%', $character) => 0.96,
                strlen($character) > 1 => 1.0,
                $character >= 'A' && $character <= 'Z' => 0.8,
                default => 0.67,
            };
        }

        return $width * $size;
    }

    private function escape(string $text): string
    {
        $text = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $text = preg_replace('/[\x00-\x1f\x7f]/', '', $text === false ? '' : $text);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) $text);
    }

    /**
     * @param  array<int, array<int, string>>  $pages
     */
    private function assemble(array $pages): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>',
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];

        foreach ($pages as $index => $commands) {
            $pageNumber = 7 + $index * 2;
            $contentNumber = $pageNumber + 1;
            $kids[] = $pageNumber.' 0 R';
            $commands[] = 'BT /F1 9 Tf 1 0 0 1 280 30 Tm ('.($index + 1).' / '.count($pages).') Tj ET';
            $stream = implode("\n", $commands)."\n";
            $objects[$pageNumber] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R /F4 6 0 R >> >> /Contents '.$contentNumber.' 0 R >>';
            $objects[$contentNumber] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }
}
