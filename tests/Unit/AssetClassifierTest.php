<?php

namespace Tests\Unit;

use App\Services\AssetClassifier;
use PHPUnit\Framework\TestCase;

class AssetClassifierTest extends TestCase
{
    public function test_classifies_synced_instruments_without_an_asset_class(): void
    {
        $c = fn (string $kind, string $sym, string $name, ?string $sector = 'Funds') => AssetClassifier::classify(null, $kind, $sym, $name, $sector);
        $this->assertSame('us_equity', $c('equity', 'EXMP', 'Example Corp', 'Information Technology'));
        $this->assertSame('real_estate', $c('equity', 'EXRE', 'Example Realty', 'Real Estate'));
        $this->assertSame('intl_equity', AssetClassifier::classify(null, 'equity', 'EXJP', 'Example KK', 'Industrials', 'JP'));
        $this->assertSame('us_equity', $c('etf', 'SPY', 'SPDR S&P 500 ETF Trust'));
        $this->assertSame('us_equity', $c('etf', 'QQQM', 'Invesco NASDAQ 100 ETF'));
        $this->assertSame('cash', $c('etf', 'SGOV', 'iShares 0-3 Month Treasury Bond ETF'));
        $this->assertSame('cash', $c('etf', 'SWVXX', 'Schwab Value Advantage Money Fund'));
        $this->assertSame('bonds', $c('etf', 'PAAA', 'PGIM AAA CLO ETF'));
        $this->assertSame('bonds', $c('etf', 'PLSRX', 'Aristotle Strategic Income Fund Class I'));
        $this->assertSame('intl_equity', $c('etf', 'FSPSX', 'Fidelity International Index Fund'));
        $this->assertSame('em_equity', $c('etf', 'AVEM', 'Avantis Emerging Markets Equity ETF'));
        $this->assertSame('alternatives', $c('etf', 'FTLS', 'First Trust Long/Short Equity ETF'));
        $this->assertSame('alternatives', $c('etf', 'CBHIX', 'Victory Market Neutral Income Fund Class I'));
        $this->assertSame('alternatives', $c('etf', 'BUFR', 'First Trust Cboe Vest Fund of Buffer ETFs'));
        $this->assertSame('private_equity', $c('etf', 'PIIVX', 'The Private Shares Fund'));
        $this->assertSame('crypto', $c('crypto', 'BTC', 'Bitcoin', null));
        $this->assertSame('cash', $c('cash', 'CASH', 'Cash', null));
        $this->assertNull($c('equity', 'WXYZAX', 'WXYZAX', 'Other'));
        $this->assertNull($c('etf', 'EXTDX', 'Example Target Retirement 2050 Fund'));
        $this->assertSame('bonds', AssetClassifier::classify('bonds', 'etf', 'SPY', 'SPDR S&P 500 ETF Trust', 'Funds'), 'a recorded class wins');
    }
}
