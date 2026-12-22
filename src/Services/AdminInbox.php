<?php

declare(strict_types=1);

namespace ContactModule\Services;

use ContactModule\DTO\MessageDateRange;
use PDO;
use PDOStatement;

final readonly class AdminInbox
{
    private const COLUMNS = [
        'created_at' => 'Recibido (UTC)',
        'name' => 'Nombre',
        'email' => 'Correo',
        'phone' => 'Teléfono',
        'subject' => 'Asunto',
        'message' => 'Mensaje',
        'form_id' => 'Formulario',
        'source_url' => 'Origen',
        'extra_fields' => 'Campos adicionales',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function query(MessageDateRange $range, ?int $limit, int $offset): PDOStatement
    {
        $conditions = $dates = [];
        if ($range->from !== '') {
            $conditions[] = 'created_at >= :from_date';
            $dates[':from_date'] = $range->from . 'T00:00:00Z';
        }
        if ($range->to !== '') {
            $conditions[] = 'created_at <= :to_date';
            $dates[':to_date'] = $range->to . 'T23:59:59Z';
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $pagination = $limit === null ? '' : ' LIMIT :limit OFFSET :offset';
        $columns = implode(', ', array_keys(self::COLUMNS));
        if ($limit === null && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $buffered = class_exists(\Pdo\Mysql::class)
                ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
            $this->pdo->setAttribute($buffered, false);
        }
        $query = $this->pdo->prepare("SELECT $columns FROM submissions$where ORDER BY id DESC$pagination");
        foreach ($dates as $parameter => $value) {
            $query->bindValue($parameter, $value, PDO::PARAM_STR);
        }
        if ($limit !== null) {
            $query->bindValue(':limit', $limit, PDO::PARAM_INT);
            $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $query->execute();

        return $query;
    }

    /** @param resource $stream */
    public function writeCsv(PDOStatement $query, $stream): void
    {
        fwrite($stream, "\xEF\xBB\xBF");
        if (fputcsv($stream, array_values(self::COLUMNS), escape: '', eol: "\r\n") === false) {
            return;
        }
        while (true) {
            /** @var list<string>|false $row The selected columns are non-null strings in both schemas. */
            $row = $query->fetch(PDO::FETCH_NUM);
            if ($row === false) {
                return;
            }
            $cells = array_map(self::csvCell(...), $row);
            if (fputcsv($stream, $cells, escape: '', eol: "\r\n") === false) {
                return;
            }
        }
    }

    private static function csvCell(string $value): string
    {
        // Keep spreadsheet formula prefixes as text, including after leading whitespace.
        return preg_match('/\A(?:[\t\r\n]|[\p{Z}\s]*[=+@\-＝＋－＠])/u', $value) === 1
            ? "'" . $value : $value;
    }
}
