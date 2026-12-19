<?php

namespace App\Enums;

enum LogoRenderStatus: string
{
    case Queued = 'queued';

    /** A worker has it; without news it goes back to the queue. */
    case Taken = 'taken';

    case Done = 'done';

    /** A person has to look at it. It may come without a video. */
    case Review = 'review';

    /** The logo is no good for it; the message says why. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'En fila',
            self::Taken => 'Animando',
            self::Done => 'Lista',
            self::Review => 'Por revisar',
            self::Failed => 'No se pudo',
        };
    }

    /**
     * @return list<self>
     */
    public static function pending(): array
    {
        return [self::Queued, self::Taken];
    }
}
