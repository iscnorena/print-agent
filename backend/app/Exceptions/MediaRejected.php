<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A file the customer sent that cannot go into an order. The message is
 * written for the customer (Mexican Spanish) and sent back as is.
 */
class MediaRejected extends RuntimeException
{
    public static function oneDocumentAtATime(): self
    {
        return new self('Sube un documento a la vez, o varias fotos juntas.');
    }

    public static function busy(): self
    {
        return new self('Estamos convirtiendo otro archivo. Intenta otra vez en un minuto.');
    }

    public static function photoTooBig(): self
    {
        return new self('Esa foto es demasiado grande para abrirla. ¿Me la mandas en un tamaño más chico?');
    }

    public static function unsupported(): self
    {
        return new self('Ese tipo de archivo no lo puedo imprimir. Recibo PDF, Word, Excel, PowerPoint, Publisher y fotos (JPG, PNG, HEIC o WEBP).');
    }

    public static function photoNotConverted(): self
    {
        return new self('No pude abrir esa foto. ¿Me la mandas como foto (no como documento) o en JPG?');
    }

    public static function notConverted(string $label): self
    {
        return new self("No pude abrir ese archivo de {$label}. ¿Me lo mandas en PDF? (En {$label}: Archivo → Guardar como → PDF.)");
    }

    public static function tooLarge(int $maxKb): self
    {
        return new self('Ese archivo pesa más de '.intdiv($maxKb, 1024).' MB y no lo puedo recibir. ¿Me mandas uno más ligero?');
    }

    public static function damaged(): self
    {
        return new self('No pude abrir ese archivo; parece dañado. ¿Me lo vuelves a mandar?');
    }

    public static function passwordProtected(): self
    {
        return new self('Ese PDF tiene contraseña y no lo puedo abrir. ¿Me lo mandas sin contraseña?');
    }

    public static function businessNotReady(): self
    {
        return new self('Por el momento no estamos recibiendo archivos por aquí. Pasa a la papelería y con gusto te atendemos.');
    }
}
