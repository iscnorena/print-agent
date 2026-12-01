<?php

/*
| Tools to read PDFs and draw their pages (poppler-utils), and LibreOffice to
| turn Word, Excel, PowerPoint and Publisher into PDF. On Ubuntu:
| apt install poppler-utils libreoffice-writer-nogui libreoffice-calc-nogui \
|   libreoffice-impress-nogui libreoffice-draw-nogui fonts-liberation \
|   fonts-crosextra-carlito fonts-crosextra-caladea
*/

return [

    'pdfinfo' => env('PDFINFO_PATH', 'pdfinfo'),

    'pdftoppm' => env('PDFTOPPM_PATH', 'pdftoppm'),

    'soffice' => env('SOFFICE_PATH', 'soffice'),

    /*
    | Seconds one conversion may take before the customer is asked for a PDF.
    */
    'convert_timeout' => (int) env('DOCUMENTS_CONVERT_TIMEOUT', 120),

    /*
    | A pixel counts as "color" when its channels differ by more than this (0-255),
    | so gray text, scanned shadows and slightly tinted paper stay black and white.
    */
    'color_threshold' => (int) env('DOCUMENTS_COLOR_THRESHOLD', 48),

    /*
    | Below this share of the page in color, the page prints in grayscale and is
    | charged as black and white (a colored dot or logo corner does not count).
    */
    'min_color_area' => (float) env('DOCUMENTS_MIN_COLOR_AREA', 0.002),

    /*
    | Up to this share of the page in color it is "half page" color.
    */
    'half_page_area' => (float) env('DOCUMENTS_HALF_PAGE_AREA', 0.5),

];
