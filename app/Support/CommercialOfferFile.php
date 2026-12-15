<?php

namespace App\Support;

/**
 * Имя клиента в КП и имя PDF-файла.
 *
 * client_name шёл в путь Storage (commercial-offers/Y/m/КП_{client_name}_{date}.pdf) и в
 * Content-Disposition как есть: «../» уводил файл из каталога, кавычки и переводы строк
 * ломали заголовок.
 */
final class CommercialOfferFile
{
    /** Имя клиента для PDF и журнала: без «/», «\», «..» и управляющих символов. */
    public static function sanitizeClientName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name);
        $name = str_replace(['/', '\\'], ' ', $name);
        // «..» и длиннее схлопываем в одну точку, пока не останется ни одной пары.
        $name = (string) preg_replace('/\.{2,}/', '.', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = trim($name, " .\t");

        return $name !== '' ? mb_substr($name, 0, 255) : 'Клиент';
    }

    /** КП_{клиент}_{дата}.pdf: только буквы, цифры, «-» и «_». */
    public static function fileName(string $clientName, string $date): string
    {
        $client = (string) preg_replace('/[^\p{L}\p{N}_-]+/u', '_', self::sanitizeClientName($clientName));
        $client = trim((string) preg_replace('/_+/', '_', $client), '_');
        $client = mb_substr($client !== '' ? $client : 'Клиент', 0, 80);

        $date = (string) preg_replace('/[^0-9-]+/', '-', str_replace('.', '-', $date));
        $date = trim($date, '-');

        return sprintf('КП_%s_%s.pdf', $client, $date !== '' ? $date : date('d-m-Y'));
    }
}
