<?php

use CsCannon\Blockchains\Ethereum\DataSource\AlchemyDataSource;
use PHPUnit\Framework\TestCase;

/**
 * Alchemy's getNFTsForOwner gives token ids in decimal without metadata and in hex with it.
 * Real case (Spells of Genesis, 2026-12): a wallet holding 12, 40, 140, 190, 358, 378, 1247
 * was shown 18, 64, 320, 400, 856, 888, 4679 — the decimal ids read as hex.
 */
class AlchemyTokenIdTest extends TestCase
{
    public function testDecimalIdsStayDecimal()
    {
        $owned = ['12', '40', '140', '190', '358', '378', '1247'];
        foreach ($owned as $id) {
            $this->assertSame($id, AlchemyDataSource::tokenIdToDecimalString($id));
        }
    }

    public function testHexIdsAreConverted()
    {
        $this->assertSame('12', AlchemyDataSource::tokenIdToDecimalString('0x000000000000000000000000000000000000000000000000000000000000000c'));
        $this->assertSame('1247', AlchemyDataSource::tokenIdToDecimalString('0x4df'));
        $this->assertSame('0', AlchemyDataSource::tokenIdToDecimalString('0x0'));
    }

    public function testLargeIdsKeepTheirPrecision()
    {
        $big = '117021687546193222914933092081101052047687849220899094911558194051200436494042561694567793016';
        $this->assertSame($big, AlchemyDataSource::tokenIdToDecimalString($big));
        $this->assertSame('18446744073709551616', AlchemyDataSource::tokenIdToDecimalString('0x10000000000000000'));
    }

    public function testLeadingZerosAndJunk()
    {
        $this->assertSame('7', AlchemyDataSource::tokenIdToDecimalString('007'));
        $this->assertSame('0', AlchemyDataSource::tokenIdToDecimalString('0'));
        $this->assertNull(AlchemyDataSource::tokenIdToDecimalString(''));
        $this->assertNull(AlchemyDataSource::tokenIdToDecimalString('12a'));
        $this->assertNull(AlchemyDataSource::tokenIdToDecimalString('0xzz'));
    }
}
