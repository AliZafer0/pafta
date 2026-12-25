<?php

declare(strict_types=1);

namespace Pafta\Auth;

use Pafta\Config;

/**
 * Bölge yetkileri. Üç tür bölge vardır:
 *  - ortak: sahibi yok (giriş yapmadan çizilmiş ya da hesaplardan önceki bölgeler). Herkes görür.
 *  - özel: bir kullanıcının. Yalnız sahibi görür; başkası için yokmuş gibidir (404, listelerde ve kesişimlerde çıkmaz).
 *  - açık: bir kullanıcının, herkese görünür ama yalnız sahibi değiştirir (başkasına 403).
 *
 * Ortak bölgeyi giriş yapmış herkes, ANONYMOUS_WRITES açıksa (öntanımlı) giriş yapmamışlar da değiştirir.
 * Giriş yapmış kullanıcının yeni bölgesi ona ait ve özel olur; giriş yapmamışınki ortak olur.
 *
 * Sorgular WHERE koşulunu buradan alır; koşul her zaman `zones` tablosunun sütunlarına bakar.
 */
final class Access
{
    public function __construct(
        public readonly ?int $userId,
        public readonly bool $anonymousWrites = true,
    ) {
    }

    public static function current(): self
    {
        return new self(Auth::user()['id'] ?? null, Config::bool('ANONYMOUS_WRITES', true));
    }

    /** Ortak bölge değiştirilebilir mi, yeni bölge eklenebilir mi. */
    public function canWriteCommon(): bool
    {
        return $this->userId !== null || $this->anonymousWrites;
    }

    /**
     * Görülebilen bölgeler için SQL koşulu ve değişkenleri.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public function readable(string $prefix = ''): array
    {
        if ($this->userId === null) {
            return ["({$prefix}owner_id IS NULL OR {$prefix}is_public = 1)", []];
        }
        return ["({$prefix}owner_id IS NULL OR {$prefix}is_public = 1 OR {$prefix}owner_id = :acc_me_r)", [':acc_me_r' => $this->userId]];
    }

    /**
     * Değiştirilebilen bölgeler için SQL koşulu ve değişkenleri.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public function writable(string $prefix = ''): array
    {
        $common = $this->canWriteCommon() ? "{$prefix}owner_id IS NULL" : '0';
        if ($this->userId === null) {
            return ["($common)", []];
        }
        return ["($common OR {$prefix}owner_id = :acc_me_w)", [':acc_me_w' => $this->userId]];
    }

    /**
     * Satırın sahiplik bilgisi (API'de): `mine`, `common` ya da `other`; görünür mü, değiştirilebilir mi.
     * Başkasının kimliği verilmez; yalnız açık bölgede sahibin kullanıcı adı.
     *
     * @param array<string, mixed> $row owner_id, is_public, owner_name
     * @return array{ownership: string, public: bool, editable: bool, owner_name?: string}
     */
    public function describe(array $row): array
    {
        $owner = $row['owner_id'] === null ? null : (int) $row['owner_id'];
        $ownership = $owner === null ? 'common' : ($owner === $this->userId ? 'mine' : 'other');
        $out = [
            'ownership' => $ownership,
            'public' => $owner === null || (bool) $row['is_public'],
            'editable' => $ownership === 'mine' || ($ownership === 'common' && $this->canWriteCommon()),
        ];
        if ($ownership === 'other' && isset($row['owner_name'])) {
            $out['owner_name'] = (string) $row['owner_name'];
        }
        return $out;
    }
}
