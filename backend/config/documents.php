<?php

/*
| Tools to read PDFs and draw their pages (poppler-utils), and LibreOffice to
| turn Word, Excel, PowerPoint and Publisher into PDF. On Ubuntu:
| apt install poppler-utils libreoffice-writer-nogui libreoffice-calc-nogui \
|   libreoffice-impress-nogui libreoffice-draw-nogui fonts-liberation \
|   fonts-crosextra-carlito fonts-crosextra-caladea \
|   libheif-examples libheif-plugin-libde265
| (the last two read iPhone HEIC photos; WEBP and AVIF go through PHP's gd).
*/

return [

    'pdfinfo' => env('PDFINFO_PATH', 'pdfinfo'),

    'pdftoppm' => env('PDFTOPPM_PATH', 'pdftoppm'),

    'pdftocairo' => env('PDFTOCAIRO_PATH', 'pdftocairo'),

    /*
    | Joins, splits and rotates PDFs for the counter's PDF tools (apt install qpdf).
    */
    'qpdf' => env('QPDF_PATH', 'qpdf'),

    /*
    | Seconds fitting a PDF to letter may take; after that it prints as it came
    | and the agent's "fit to page" takes care of the size.
    */
    'letter_timeout' => (int) env('DOCUMENTS_LETTER_TIMEOUT', 20),

    'soffice' => env('SOFFICE_PATH', 'soffice'),

    'heif_convert' => env('HEIF_CONVERT_PATH', 'heif-convert'),

    /*
    | A photo printed below this many dots per inch looks blurry on plain paper,
    | so the bot warns before confirming. WhatsApp sends photos at about 1600 px:
    | a whole letter sheet is ~150 dpi (fine); a 640 px picture is ~60 dpi (blurry).
    */
    'photo_min_dpi' => (int) env('DOCUMENTS_PHOTO_MIN_DPI', 120),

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
    | Below this share of the page in color, the page is
    | charged as one without color (a colored dot or logo corner does not count).
    */
    'min_color_area' => (float) env('DOCUMENTS_MIN_COLOR_AREA', 0.002),

    /*
    | Soft color (the frame and seals of a birth certificate, a pastel background) is not
    | vivid, but the customer sees it: a page with this much of it is a color page too.
    | The paper's own tint, as in a scan, is taken out first.
    */
    'pale_threshold' => (int) env('DOCUMENTS_PALE_THRESHOLD', 16),
    'min_pale_area' => (float) env('DOCUMENTS_MIN_PALE_AREA', 0.03),

    /*
    | Up to this share of the page in color it is "half page" color.
    */
    'half_page_area' => (float) env('DOCUMENTS_HALF_PAGE_AREA', 0.5),

];
