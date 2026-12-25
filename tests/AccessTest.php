<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Auth\Access;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase
{
    public function testSqlConditions(): void
    {
        $anon = new Access(null);
        self::assertSame(['(owner_id IS NULL OR is_public = 1)', []], $anon->readable());
        self::assertSame(['(owner_id IS NULL)', []], $anon->writable());
        $kapali = new Access(null, anonymousWrites: false);
        self::assertSame(['(0)', []], $kapali->writable(), 'girişsiz yazma kapalıysa hiçbir şey değiştirilemez');
        self::assertFalse($kapali->canWriteCommon());

        $ali = new Access(7, anonymousWrites: false);
        self::assertSame(['(z.owner_id IS NULL OR z.is_public = 1 OR z.owner_id = :acc_me_r)', [':acc_me_r' => 7]], $ali->readable('z.'));
        self::assertSame(['(owner_id IS NULL OR owner_id = :acc_me_w)', [':acc_me_w' => 7]], $ali->writable(), 'giriş yapan ortak bölgeyi değiştirir');
    }

    public function testDescribe(): void
    {
        $ali = new Access(7);
        self::assertSame(['ownership' => 'mine', 'public' => false, 'editable' => true], $ali->describe(['owner_id' => '7', 'is_public' => '0', 'owner_name' => 'ali']));
        self::assertSame(['ownership' => 'other', 'public' => true, 'editable' => false, 'owner_name' => 'ayse'], $ali->describe(['owner_id' => 8, 'is_public' => 1, 'owner_name' => 'ayse']));
        self::assertSame(['ownership' => 'common', 'public' => true, 'editable' => true], $ali->describe(['owner_id' => null, 'is_public' => 0, 'owner_name' => null]));
        self::assertFalse((new Access(null, false))->describe(['owner_id' => null, 'is_public' => 0])['editable']);
    }
}
