<?php

namespace App\Services\Logos;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Exceptions\MediaRejected;
use App\Jobs\TellLogoResult;
use App\Models\Business;
use App\Models\Customer;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Services\Alerts\TelegramClient;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The life of an animated logo: the customer's file, the queue of videos to make and their results.
 * The videos are made by a separate worker that asks for them (routes "logos.*"), because opening
 * strangers' files in a browser is kept away from this project.
 */
class LogoDesk
{
    public const MAX_LOGO_BYTES = 10 * 1024 * 1024;

    /** WhatsApp's limit for a video. */
    public const MAX_VIDEO_BYTES = 16 * 1024 * 1024;

    /** A render without news for this long goes back to the queue: the worker stopped or lost the network. */
    private const TAKEN_MINUTES = 10;

    private const MAX_ATTEMPTS = 3;

    private const EXTENSIONS = ['image/svg+xml' => 'svg', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(private TelegramClient $telegram) {}

    public function start(Business $business, ?Customer $customer): LogoOrder
    {
        return LogoOrder::create(['business_id' => $business->id, 'customer_id' => $customer?->id, 'status' => LogoOrderStatus::AwaitingLogo]);
    }

    /**
     * Keep the file exactly as it came: turning it into a PDF, as for printing, would lose the
     * transparency. Sending another one replaces it.
     *
     * @throws MediaRejected when it is no logo we can animate (the message is for the customer)
     */
    public function keepLogo(LogoOrder $order, string $contents, ?string $name): void
    {
        if (strlen($contents) > self::MAX_LOGO_BYTES) {
            throw new MediaRejected('Tu logo pesa más de 10 MB. Mándame uno más ligero, en PNG o SVG.');
        }
        $mime = self::mime($contents);
        if ($mime === null) {
            throw new MediaRejected('Ese archivo no me sirve para animarlo. Mándame tu logo en PNG, SVG, JPG o WebP.');
        }

        $disk = Storage::disk(config('printing.disk'));
        $old = $order->logo_path;
        $path = $order->storageDir().'/'.Str::uuid().'.'.self::EXTENSIONS[$mime];
        $disk->put($path, $contents);
        $order->update([
            'status' => LogoOrderStatus::Choosing,
            'logo_name' => mb_substr(trim(basename(str_replace('\\', '/', (string) $name))), -200) ?: 'logo.'.self::EXTENSIONS[$mime],
            'logo_path' => $path,
            'logo_mime' => $mime,
        ]);
        if ($old !== null) {
            $disk->delete($old);
        }
    }

    /**
     * Put a video in the queue: a sample, or the final one once it is paid.
     */
    public function request(LogoOrder $order, LogoAnimation $animation, bool $final = false, ?string $background = null): LogoRender
    {
        if ($animation->needsSvg() && ! $order->isSvg()) {
            throw new InvalidArgumentException('That animation needs an SVG.');
        }
        if ($final && $order->paid_at === null) {
            throw new InvalidArgumentException('The final video is made once the order is paid.');
        }

        if (! $final) {
            $order->update(['status' => LogoOrderStatus::Rendering]);
        }

        return $order->renders()->create([
            'animation' => $animation,
            'is_final' => $final,
            'background' => $background,
            'status' => LogoRenderStatus::Queued,
        ]);
    }

    /**
     * Samples of the last 24 hours; the ones that failed do not count against the customer.
     */
    public function samplesToday(Customer $customer): int
    {
        return LogoRender::query()
            ->whereHas('order', fn ($query) => $query->where('customer_id', $customer->id))
            ->where('is_final', false)
            ->where('status', '!=', LogoRenderStatus::Failed)
            ->where('created_at', '>', now()->subDay())
            ->count();
    }

    /**
     * The customer wants this sample: folio, and a notice for the shop to charge it.
     */
    public function choose(LogoOrder $order, LogoRender $sample): void
    {
        $phone = (string) $order->customer?->phone;
        $order->update([
            'status' => LogoOrderStatus::Chosen,
            'folio' => 'L'.$order->id.($phone !== '' ? '-'.substr($phone, -4) : ''),
            'animation' => $sample->animation,
            'accepted_at' => now(),
        ]);
        $owner = $order->business->sender();
        $this->tell($owner, "Quieren un logo animado, falta cobrarlo\nFolio {$order->folio} · {$sample->animation->label()}"
            .($order->business_id !== $owner->id ? "\nPedido en {$order->business->name}" : '')
            .($phone !== '' ? "\nhttps://wa.me/52{$phone}" : ''));
    }

    public function cancel(LogoOrder $order): void
    {
        // One the worker already has ends by itself, and nobody hears about it.
        $order->renders()->where('status', LogoRenderStatus::Queued)->delete();
        $order->update(['status' => LogoOrderStatus::Cancelled]);
    }

    /**
     * Hand the oldest pending render to the worker, or null when there is none.
     */
    public function take(): ?LogoRender
    {
        while (true) {
            $render = LogoRender::query()
                ->where(fn ($query) => $query
                    ->where('status', LogoRenderStatus::Queued)
                    ->orWhere(fn ($query) => $query->where('status', LogoRenderStatus::Taken)->where('taken_at', '<=', now()->subMinutes(self::TAKEN_MINUTES))))
                ->with('order.business')
                ->orderBy('id')
                ->first();
            if ($render === null) {
                return null;
            }
            if ($render->attempts >= self::MAX_ATTEMPTS) {
                $this->finish($render, LogoRenderStatus::Review, 'No se terminó en '.self::MAX_ATTEMPTS.' intentos.');

                continue;
            }

            // Only if nobody took it since we read it (SQLite has no row locks).
            $taken = LogoRender::query()
                ->whereKey($render->id)
                ->where('status', $render->status)
                ->where('attempts', $render->attempts)
                ->update(['status' => LogoRenderStatus::Taken, 'taken_at' => now(), 'attempts' => $render->attempts + 1]);
            if ($taken === 1) {
                return $render->refresh();
            }
        }
    }

    public function logo(LogoRender $render): ?string
    {
        return Storage::disk(config('printing.disk'))->get($render->order->logo_path);
    }

    /**
     * Keep the video; sending it again replaces the one before.
     */
    public function keepVideo(LogoRender $render, string $mp4): void
    {
        $disk = Storage::disk(config('printing.disk'));
        $old = $render->video_path;
        $path = $render->order->storageDir().'/'.Str::uuid().'.mp4';
        $disk->put($path, $mp4);
        $render->update(['video_path' => $path]);
        if ($old !== null) {
            $disk->delete($old);
        }
    }

    /**
     * Close a render. False when it was already closed, so a repeated report does nothing.
     */
    public function finish(LogoRender $render, LogoRenderStatus $status, ?string $message = null): bool
    {
        if ($status === LogoRenderStatus::Done && $render->video_path === null) {
            $status = LogoRenderStatus::Review;
            $message = 'Se reportó lista, pero no llegó el video.';
        }
        $closed = LogoRender::query()
            ->whereKey($render->id)
            ->whereIn('status', LogoRenderStatus::pending())
            ->update(['status' => $status, 'message' => $message !== null ? Str::limit($message, 480) : null, 'finished_at' => now()]);
        $render->refresh();
        if ($closed !== 1) {
            return false;
        }

        if ($status === LogoRenderStatus::Review) {
            $this->tell($render->order->business->sender(), "Un logo animado necesita que lo revises\nMuestra {$render->id}, {$render->animation->label()}\n{$render->message}");
        }
        $this->tellCustomer($render);

        return true;
    }

    /**
     * What a person decided about a sample in review: send it, or say why not. False when it cannot be done.
     */
    public function resolve(LogoRender $render, ?string $rejection): bool
    {
        if ($render->status !== LogoRenderStatus::Review || ($rejection === null && $render->video_path === null)) {
            return false;
        }
        $render->update([
            'status' => $rejection === null ? LogoRenderStatus::Done : LogoRenderStatus::Failed,
            'message' => $rejection ?? $render->message,
            'told_at' => null,
        ]);
        $this->tellCustomer($render);

        return true;
    }

    /**
     * A notice from the worker for whoever runs the service. False when nobody got it.
     */
    public function notifyOwner(string $text): bool
    {
        $business = Business::firstWhere('subdomain', config('logos.business'));

        return $business !== null && $this->tell($business, $text);
    }

    public function deleteFiles(LogoOrder $order): void
    {
        Storage::disk(config('printing.disk'))->deleteDirectory($order->storageDir());
        $order->update(['files_deleted_at' => now()]);
    }

    private function tellCustomer(LogoRender $render): void
    {
        if ($render->order->customer_id !== null && ! $render->is_final) {
            TellLogoResult::dispatch($render->id)->onQueue(config('whatsapp.queue'));
        }
    }

    private function tell(Business $business, string $text): bool
    {
        $sent = false;
        foreach ($business->telegram_chat_ids ?? [] as $chat) {
            $sent = $this->telegram->send($chat, $text) || $sent;
        }

        return $sent;
    }

    /**
     * What the file really is, whatever its name says.
     */
    private static function mime(string $contents): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: '';
        if (isset(self::EXTENSIONS[$mime])) {
            return $mime;
        }

        // An SVG that starts with comments or a DOCTYPE is reported as XML, HTML or text.
        return (str_starts_with($mime, 'text/') || $mime === 'application/xml') && preg_match('/<(?:[\w-]+:)?svg[\s>]/i', substr($contents, 0, 4096)) === 1
            ? 'image/svg+xml'
            : null;
    }
}
