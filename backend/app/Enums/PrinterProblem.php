<?php

namespace App\Enums;

/**
 * Why a printer cannot print right now, as the shop is told about it.
 */
enum PrinterProblem: string
{
    /** The computer with the agent stopped answering: off, asleep, no internet or the agent closed. */
    case AgentOffline = 'agent_offline';

    case PrinterOffline = 'offline';

    case NoPaper = 'no_paper';

    case Jammed = 'jammed';

    case DoorOpen = 'door_open';

    case NoInk = 'no_ink';

    case Error = 'error';

    /** The computer does not have the configured printer installed. */
    case Missing = 'missing';

    /** Jobs wait in its queue and do not come out, with no other reason known. */
    case Stuck = 'stuck';

    /**
     * What the agent reports, as a problem (null when the printer is fine or the state is unknown).
     */
    public static function fromAgentState(?string $state): ?self
    {
        return in_array($state, [null, 'ok', 'unknown'], true) ? null : (self::tryFrom($state) ?? self::Error);
    }

    /**
     * What is wrong and what to do, for the counter banner and the phone.
     */
    public function message(string $printer, ?string $detail = null): string
    {
        return match ($this) {
            self::AgentOffline => "La computadora de la {$printer} no responde. Revisa que esté prendida, con internet y sin suspender, y que el agente esté abierto.",
            self::PrinterOffline => "La {$printer} está apagada o desconectada. Préndela o revisa su cable o WiFi.",
            self::NoPaper => "La {$printer} se quedó sin papel.",
            self::Jammed => "La {$printer} tiene papel atorado.",
            self::DoorOpen => "La {$printer} tiene la tapa abierta.",
            self::NoInk => "La {$printer} se quedó sin tinta.",
            self::Error => "La {$printer} marca un error".($detail ? ": {$detail}" : '').'.',
            self::Missing => "La computadora del agente no encuentra la {$printer}. Revisa que esté instalada con el mismo nombre.",
            self::Stuck => "La {$printer} tiene trabajos en cola que no salen.",
        };
    }
}
