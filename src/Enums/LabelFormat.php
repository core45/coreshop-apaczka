<?php

declare(strict_types=1);

namespace Core45\Apaczka\Enums;

/**
 * Label file format. waybill/{id}/ answers with a base64 PDF only (api facts, CONFIRMED), so
 * Pdf is the sole case; a further case needs a confirmed second format first.
 */
enum LabelFormat: string
{
    case Pdf = 'pdf';

    public function mimeType(): string
    {
        return 'application/pdf';
    }

    public function extension(): string
    {
        return $this->value;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [self::Pdf->value => 'PDF'];
    }
}
