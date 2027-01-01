<?php

declare(strict_types=1);

namespace App\Support\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * An HTML document as PDF, with the Ethiopic font inside and nothing fetched from anywhere
 * (ADR 0009: remote loading off, files only from the font folder).
 *
 * dompdf writes no accessibility tags. Whoever hands out such a PDF ships its HTML beside it,
 * which has the headings and tables a screen reader needs (Doc 17 section 13, D-14).
 */
final class PdfDocument
{
    public static function html(string $title, string $body, string $language, string $watermark): string
    {
        [$title, $watermark] = [e($title), e($watermark)];

        return <<<HTML
            <!doctype html>
            <html lang="{$language}">
            <head>
            <meta charset="utf-8">
            <title>{$title}</title>
            <style>
                body { font-family: 'NotoSansEthiopic', sans-serif; font-size: 11px; color: #111; }
                h1 { font-size: 18px; margin: 0 0 4px; }
                h2 { font-size: 14px; margin: 18px 0 6px; }
                table { width: 100%; border-collapse: collapse; margin: 6px 0 12px; }
                th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; word-wrap: break-word; }
                th { background: #f0f0f0; }
                .watermark { color: #666; font-size: 9px; margin-bottom: 12px; border-bottom: 1px solid #ccc; padding-bottom: 6px; }
                .mono { font-family: monospace; font-size: 9px; }
                .small { font-size: 9px; color: #444; }
            </style>
            </head>
            <body>
            <p class="watermark">{$watermark}</p>
            <h1>{$title}</h1>
            {$body}
            </body>
            </html>
            HTML;
    }

    public static function fromHtml(string $html, string $orientation = 'portrait'): string
    {
        $fonts = resource_path('fonts');
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setChroot($fonts);

        $font = "<style>@font-face { font-family: 'NotoSansEthiopic'; src: url('{$fonts}/NotoSansEthiopic-Regular.ttf') format('truetype'); }</style>";
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(str_replace('</head>', $font.'</head>', $html), 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param  list<string>  $head
     * @param  iterable<list<string|int|null>>  $rows  plain text, escaped here
     */
    public static function table(array $head, iterable $rows): string
    {
        $html = '<table><thead><tr>'.implode('', array_map(static fn (string $h): string => '<th scope="col">'.e($h).'</th>', $head)).'</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>'.implode('', array_map(static fn (string|int|null $c): string => '<td>'.e((string) $c).'</td>', $row)).'</tr>';
        }

        return $html.'</tbody></table>';
    }
}
