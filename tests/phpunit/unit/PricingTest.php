<?php
declare(strict_types=1);

namespace WCPM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCPM\Pricing;

final class PricingTest extends TestCase
{
    public function testNormalizeRuleAcceptsAllSupportedModes(): void
    {
        foreach (Pricing::MODES as $mode) {
            $result = Pricing::normalizeRule(['field' => 'regular_price', 'mode' => $mode, 'amount' => '12.34567']);
            $this->assertTrue($result['ok'], $mode);
            $this->assertSame('regular_price', $result['rule']['field']);
            $this->assertSame($mode, $result['rule']['mode']);
            $this->assertSame(12.3457, $result['rule']['amount']);
        }
        $sale = Pricing::normalizeRule(['field' => 'sale_price', 'mode' => 'set', 'amount' => '0']);
        $this->assertTrue($sale['ok']);
        $this->assertSame(0.0, $sale['rule']['amount']);
    }

    public function testNormalizeRuleRejectsInvalidInputs(): void
    {
        $cases = [
            'not array' => 'nope',
            'bad field' => ['field' => 'price', 'mode' => 'set', 'amount' => 10],
            'bad mode' => ['field' => 'regular_price', 'mode' => 'multiply', 'amount' => 10],
            'missing amount' => ['field' => 'regular_price', 'mode' => 'set'],
            'non numeric' => ['field' => 'regular_price', 'mode' => 'set', 'amount' => '10abc'],
            'empty numeric' => ['field' => 'regular_price', 'mode' => 'set', 'amount' => ''],
            'negative' => ['field' => 'regular_price', 'mode' => 'set', 'amount' => '-5'],
            'array amount' => ['field' => 'regular_price', 'mode' => 'set', 'amount' => [1]],
            'infinity' => ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 'INF'],
            'percent too high' => ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => (string) (Pricing::MAX_PERCENT + 1)],
            'fixed too high' => ['field' => 'regular_price', 'mode' => 'fixed_increase', 'amount' => (string) (Pricing::MAX_AMOUNT + 1)],
        ];
        foreach ($cases as $label => $input) {
            $result = Pricing::normalizeRule($input);
            $this->assertFalse($result['ok'], $label);
            $this->assertNotSame('', (string) ($result['error'] ?? ''), $label);
        }
    }

    public function testNormalizePriceAndSameValue(): void
    {
        $this->assertSame('', Pricing::normalizePrice(null));
        $this->assertSame('', Pricing::normalizePrice(''));
        $this->assertSame('', Pricing::normalizePrice('abc'));
        $this->assertSame('', Pricing::normalizePrice('-2'));
        $this->assertSame('', Pricing::normalizePrice('-0.001'));
        $this->assertSame('', Pricing::normalizePrice(['1']));
        $this->assertSame('0.00', Pricing::normalizePrice('0', 2));
        $this->assertSame('100.00', Pricing::normalizePrice('100', 2));
        $this->assertSame('100.50', Pricing::normalizePrice('100.5', 2));
        $this->assertSame('100.13', Pricing::normalizePrice('100.125', 2));
        $this->assertSame('0.00', Pricing::normalizePrice('0.001', 2));
        $this->assertSame('10.000', Pricing::normalizePrice('10', 3));
        $this->assertSame('999999999.00', Pricing::normalizePrice('999999999', 2));
        $this->assertTrue(Pricing::sameValue('100', '100.00', 2));
        $this->assertTrue(Pricing::sameValue('100.00', 100, 2));
        $this->assertFalse(Pricing::sameValue('100.01', '100.00', 2));
        $this->assertTrue(Pricing::sameValue('', null, 2));
        $this->assertFalse(Pricing::sameValue('', '0', 2));
    }

    public function testComputePercentModes(): void
    {
        $up = Pricing::compute('100000', ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 10], 2);
        $this->assertTrue($up['ok']);
        $this->assertSame('110000.00', $up['value']);
        $this->assertTrue($up['changed']);
        $this->assertFalse($up['clamped']);

        $down = Pricing::compute('100000', ['field' => 'regular_price', 'mode' => 'percent_decrease', 'amount' => 15], 2);
        $this->assertSame('85000.00', $down['value']);

        $noop = Pricing::compute('100000', ['field' => 'regular_price', 'mode' => 'percent_decrease', 'amount' => 0], 2);
        $this->assertSame('100000.00', $noop['value']);
        $this->assertFalse($noop['changed']);
    }

    public function testComputeFixedModesAndClamping(): void
    {
        $inc = Pricing::compute('20000', ['field' => 'regular_price', 'mode' => 'fixed_increase', 'amount' => 5000], 2);
        $this->assertSame('25000.00', $inc['value']);
        $this->assertFalse($inc['clamped']);

        $dec = Pricing::compute('20000', ['field' => 'regular_price', 'mode' => 'fixed_decrease', 'amount' => 5000], 2);
        $this->assertSame('15000.00', $dec['value']);

        $clamp = Pricing::compute('2000', ['field' => 'regular_price', 'mode' => 'fixed_decrease', 'amount' => 9000], 2);
        $this->assertTrue($clamp['ok']);
        $this->assertSame('0.00', $clamp['value']);
        $this->assertTrue($clamp['clamped']);
        $this->assertTrue($clamp['changed']);
    }

    public function testComputeSetModeWorksOnEmptyCurrentPrice(): void
    {
        $set = Pricing::compute('', ['field' => 'sale_price', 'mode' => 'set', 'amount' => '1500.5'], 2);
        $this->assertTrue($set['ok']);
        $this->assertSame('1500.50', $set['value']);
        $this->assertTrue($set['changed']);
        $same = Pricing::compute('1500.5', ['field' => 'sale_price', 'mode' => 'set', 'amount' => '1500.5'], 2);
        $this->assertTrue($same['ok']);
        $this->assertFalse($same['changed']);
    }

    public function testComputeRequiresCurrentPriceForRelativeModes(): void
    {
        foreach (['percent_increase', 'percent_decrease', 'fixed_increase', 'fixed_decrease'] as $mode) {
            $result = Pricing::compute('', ['field' => 'regular_price', 'mode' => $mode, 'amount' => 10], 2);
            $this->assertFalse($result['ok'], $mode);
        }
    }

    public function testComputeRejectsInvalidRule(): void
    {
        $result = Pricing::compute('100', ['field' => 'bad', 'mode' => 'set', 'amount' => 10]);
        $this->assertFalse($result['ok']);
    }

    public function testComputeForSnapshotSalePriceRules(): void
    {
        $snapshot = ['regular_price' => '100000', 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''];
        $tooHigh = Pricing::computeForSnapshot($snapshot, ['field' => 'sale_price', 'mode' => 'set', 'amount' => 100000], 2);
        $this->assertFalse($tooHigh['ok']);
        $valid = Pricing::computeForSnapshot($snapshot, ['field' => 'sale_price', 'mode' => 'set', 'amount' => 80000], 2);
        $this->assertTrue($valid['ok']);
        $this->assertSame('80000.00', $valid['to']);
        $this->assertSame('', $valid['from']);
        $this->assertTrue($valid['changed']);
        $equalOk = Pricing::computeForSnapshot($snapshot, ['field' => 'sale_price', 'mode' => 'percent_increase', 'amount' => 10], 2);
        $this->assertFalse($equalOk['ok'], 'relative sale price change needs existing sale price');
        $regular = Pricing::computeForSnapshot($snapshot, ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 10], 2);
        $this->assertTrue($regular['ok']);
        $this->assertSame('regular_price', $regular['field']);
        $this->assertSame('100000.00', $regular['from']);
        $this->assertSame('110000.00', $regular['to']);
        $this->assertTrue($regular['changed']);
    }

    public function testRuleSummaryAndHashAreDeterministic(): void
    {
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => 10.0];
        $summary = Pricing::ruleSummary($rule);
        $this->assertStringContainsString('10%', $summary);
        $this->assertStringContainsString('افزایش درصدی', $summary);
        $setSummary = Pricing::ruleSummary(['field' => 'sale_price', 'mode' => 'set', 'amount' => 20000]);
        $this->assertStringContainsString('20000', $setSummary);
        $this->assertSame(Pricing::ruleSummary(['field' => 'x']), 'قاعده نامعتبر');

        $hashA = Pricing::ruleHash(['field' => 'regular_price', 'mode' => 'set', 'amount' => '10']);
        $hashB = Pricing::ruleHash(['field' => 'regular_price', 'mode' => 'set', 'amount' => 10.0]);
        $hashC = Pricing::ruleHash(['field' => 'regular_price', 'mode' => 'set', 'amount' => 11]);
        $this->assertSame($hashA, $hashB);
        $this->assertNotSame($hashA, $hashC);
        $this->assertSame(64, strlen($hashA));
    }
}
