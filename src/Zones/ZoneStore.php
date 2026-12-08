<?php

declare(strict_types=1);

namespace Pafta\Zones;

use Pafta\Config;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Bölgeleri veritabanına yazar. `MAX_ZONES` sınırı, sayma ve ekleme aynı adlandırılmış kilit
 * altında yapılarak korunur; aynı anda gelen istekler sınırı aşamaz. Birden çok kayıt tek işlemde
 * yazılır: biri bile başarısız olursa hiçbiri kalmaz.
 */
final class ZoneStore
{
    private const LOCK = 'pafta_zones_insert';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<array<string, mixed>> $rows ZoneInput::$values biçiminde
     * @return list<int> Eklenen kimlikler, sırayla
     * @throws ZoneLimitException sınır aşılacaksa (hiçbir şey yazılmaz)
     * @throws RuntimeException kilit alınamazsa
     */
    public function insertMany(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $max = (int) (Config::get('MAX_ZONES') ?? 0);
        $locked = false;
        if ($max > 0) {
            $locked = (int) $this->pdo->query("SELECT GET_LOCK('" . self::LOCK . "', 5)")->fetchColumn() === 1;
            if (!$locked) {
                throw new RuntimeException('bölge kilidi alınamadı');
            }
        }
        try {
            if ($max > 0) {
                $count = (int) $this->pdo->query('SELECT COUNT(*) FROM zones')->fetchColumn();
                if ($count + count($rows) > $max) {
                    throw new ZoneLimitException($max, max(0, $max - $count));
                }
            }
            $this->pdo->beginTransaction();
            try {
                $ids = [];
                foreach ($rows as $values) {
                    $cols = array_keys($values);
                    $sql = sprintf(
                        'INSERT INTO zones (%s) VALUES (%s)',
                        implode(', ', $cols),
                        implode(', ', array_map(static fn ($c) => ':' . $c, $cols)),
                    );
                    $params = [];
                    foreach ($values as $k => $v) {
                        $params[':' . $k] = $v;
                    }
                    $this->pdo->prepare($sql)->execute($params);
                    $ids[] = (int) $this->pdo->lastInsertId();
                }
                $this->pdo->commit();
                return $ids;
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        } finally {
            if ($locked) {
                $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
            }
        }
    }
}
