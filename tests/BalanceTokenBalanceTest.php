<?php

require_once __DIR__ . '/../vendor/autoload.php';

use CsCannon\Balance;
use CsCannon\Blockchains\BlockchainAddress;
use CsCannon\Blockchains\BlockchainContractFactory;
use CsCannon\Blockchains\BlockchainContractStandard;
use CsCannon\Blockchains\Counterparty\XcpBlockchain;
use CsCannon\Blockchains\Counterparty\XcpContract;
use PHPUnit\Framework\TestCase;

/**
 * Balance::getTokenBalance reads the decimals of the contracts addContractToken stored (no
 * database search per token), and adaptedQuantity is the quantity in whole units. No database.
 */
final class BalanceTokenBalanceTest extends TestCase
{
    private function contract(string $id, $decimals): XcpContract
    {
        $chain = $this->getMockBuilder(XcpBlockchain::class)->disableOriginalConstructor()->getMock();
        $contract = $this->getMockBuilder(XcpContract::class)->disableOriginalConstructor()
            ->onlyMethods(['getBlockchain', 'getId', 'get', 'getAdaptedDecimals'])->getMock();
        $contract->method('getBlockchain')->willReturn($chain);
        $contract->method('getId')->willReturn($id);
        $contract->method('get')->willReturnCallback(fn($ref) => $ref === BlockchainContractFactory::DECIMALS ? $decimals : null);
        // as BlockchainContract: null when the contract has no (or 0) decimals
        $contract->method('getAdaptedDecimals')->willReturnCallback(fn($n) => $decimals ? $n / 10 ** intval($decimals) : null);

        return $contract;
    }

    private function standard(): BlockchainContractStandard
    {
        $standard = $this->getMockBuilder(BlockchainContractStandard::class)->disableOriginalConstructor()->getMockForAbstractClass();
        $standard->method('getStandardName')->willReturn('Counterparty Token');
        $standard->method('getDisplayStructure')->willReturn('');

        return $standard;
    }

    public function testAdaptedQuantityFromTheStoredContracts(): void
    {
        $address = $this->getMockBuilder(BlockchainAddress::class)->disableOriginalConstructor()->getMockForAbstractClass();
        $balance = new Balance($address);

        $balance->addContractToken($this->contract('NODECIMALS', null), $this->standard(), '3');
        $balance->addContractToken($this->contract('ZERODECIMALS', '0'), $this->standard(), '1');
        $balance->addContractToken($this->contract('DIVISIBLE', 8), $this->standard(), '250000000');

        $out = [];
        foreach ($balance->getTokenBalance() as $row) {
            $out[$row['contract']] = $row['tokens'][0]['adaptedQuantity'];
        }

        $this->assertEquals(3, $out['NODECIMALS']);
        $this->assertEquals(1, $out['ZERODECIMALS'], 'a non-divisible asset holding 1 gave "0" (its number of decimals)');
        $this->assertEquals(2.5, $out['DIVISIBLE']);
    }
}
