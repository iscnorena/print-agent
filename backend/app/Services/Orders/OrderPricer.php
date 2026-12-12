<?php

namespace App\Services\Orders;

use App\Enums\OrderFileKind;
use App\Enums\PageClass;
use App\Enums\PaperSize;
use App\Enums\QrSource;
use App\Models\Order;
use App\Models\OrderFile;
use App\Services\Documents\ImageSheetComposer;
use App\Services\Documents\PdfTools;
use App\Services\Documents\ShopLegend;
use Illuminate\Support\Facades\Storage;

/**
 * Turns an order into what will print (its PDFs plus the photo sheets) and
 * prices it with the business's rates: per printed side, by how much color it has.
 */
class OrderPricer
{
    public function __construct(private ImageSheetComposer $composer, private PdfTools $pdfTools) {}

    /**
     * Build the photo sheets for the chosen number per sheet (again, if photos changed).
     */
    public function prepareImages(Order $order): void
    {
        $images = $order->files->where('kind', OrderFileKind::Image)->values();
        $disk = Storage::disk(config('printing.disk'));

        if ($order->images_pdf_path !== null) {
            $disk->delete($order->images_pdf_path);
        }

        if ($images->isEmpty() || $order->images_per_sheet === null) {
            $order->update(['images_pdf_path' => null, 'images_pdf_areas' => null]);

            return;
        }

        $pdf = $this->composer->compose(
            ImageSheetComposer::layout($images->map(fn (OrderFile $file): string => $disk->path($file->path))->all(), $order->images_per_sheet, max(1, (int) $order->copies)),
            $order->images_per_sheet,
            // Sheets with any photo of the customer's own never get the shop's legend.
            $images->every(fn (OrderFile $file): bool => $file->from_image_search) ? ShopLegend::for($order->business, QrSource::Images) : null,
        );

        $path = $order->storageDir()."/fotos-{$order->images_per_sheet}-por-hoja.pdf";
        $disk->put($path, $pdf);

        $order->update(['images_pdf_path' => $path, 'images_pdf_areas' => $this->pdfTools->colorAreas($disk->path($path))]);
    }

    /**
     * @return list<Printable>
     */
    public function printables(Order $order): array
    {
        $printables = $order->files
            ->filter(fn (OrderFile $file): bool => $file->isPaged())
            ->map(fn (OrderFile $file): Printable => new Printable(
                $file->original_name ?? 'documento.pdf',
                $file->printablePath(),
                $file->page_color_areas ?? array_fill(0, max(1, (int) $file->pages), 0.0),
                $file->page_size,
            ))
            ->values()
            ->all();

        if ($order->images_pdf_path !== null) {
            $photos = $order->files->where('kind', OrderFileKind::Image)->count();
            $name = ImageSheetComposer::label('1 foto', $photos, $order->images_per_sheet, max(1, (int) $order->copies));
            $copies = ImageSheetComposer::copiesOnSheets($order->images_per_sheet) ? 1 : null;
            $printables[] = new Printable($name, $order->images_pdf_path, $order->images_pdf_areas ?? [], copies: $copies);
        }

        return $printables;
    }

    /**
     * The business's price for one printed side of a class. An oficio file goes on
     * oficio paper when the whole order is oficio; mixed with others, on letter.
     */
    public function price(Order $order, PageClass $class, ?Printable $printable = null): float
    {
        return $order->business->pagePrice($class, $printable?->pageSize === PaperSize::Oficio && $order->isAllOficio());
    }

    /**
     * Price per page and in total, with one line per printable.
     */
    public function quote(Order $order): OrderQuote
    {
        $color = (bool) $order->color;

        $lines = [];
        $sides = 0;
        foreach ($this->printables($order) as $printable) {
            $counts = array_count_values(array_map(fn (float $area): string => PageClass::of($area, $color)->value, $printable->areas));
            $amount = array_sum(array_map(fn (string $class, int $count): float => $this->price($order, PageClass::from($class), $printable) * $count, array_keys($counts), $counts));

            $lines[] = new QuoteLine($printable->name, $printable->pages(), $counts, $amount, $printable->copiesFor((int) $order->copies));
            $sides += $printable->pages();
        }

        return new OrderQuote($lines, max(1, (int) $order->copies), $sides);
    }
}
