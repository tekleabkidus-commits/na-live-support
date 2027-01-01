# 0066 — Report files without a browser and without a spreadsheet package

## Status
Accepted — decided in session 15 (P15-15), 2027-01-01. Departs from the letter of Doc 15 T-05. Adds no dependency. Builds on ADR 0009.

## Context
Doc 15 T-05 names Browsershot for the PDF and Laravel Excel for the workbook. Neither is in the lock file. Browsershot
brings Node and a Chrome into the worker, which then opens our own pages with a session made for it; Laravel Excel brings PhpSpreadsheet,
whose ordinary writer holds the whole sheet in memory, while the queue has 256 MB and the document asks for 100,000 rows.

## Decision
1. **PDF with dompdf**, as the transcripts already do: remote loading, scripts and PHP are off, the Ethiopic font is embedded. The
   charts are drawn as vector shapes from the answer of `PanelReader`, the same one the page gets.
2. **Excel as a stream** with PHP's own `XMLWriter` and `ZipArchive`: every sheet goes row by row into a file and the parts are
   zipped at the end. Text is written as an inline string, which Excel never runs as a formula.
3. **No session is made for an export.** The file is computed for the viewer that was frozen when it was asked for, and is checked
   again when it is made and when it is written (EC-10).

## Consequences
- The file carries the numbers of the page, not a photograph of it: it looks like a printed report, and its charts are simpler.
- 100,000 rows take about 10 seconds and 5 MB of memory, a PDF under a second (`ReportExportBudgetsTest`).
- There is no browser in the worker that could be led to an address inside the network.
- A new chart type has to be drawn twice, for the screen and for paper.

## Alternatives rejected
- **Browsershot:** the picture would be exact, for a second runtime, a Chrome to keep up to date and a sign-in that no person made.
- **Laravel Excel:** right for small sheets; its streaming way gives up what it would have been chosen for.
