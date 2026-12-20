<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

final class ToolsValidationTest extends TestCase
{
    public function testLimitValidationAndDescription(): void
    {
        $tools = (new \ReflectionClass(Tools::class))->newInstanceWithoutConstructor();
        $def = array_column($tools->list(), null, 'name')['list_messages'];
        $schema = ((array) $def['inputSchema']['properties'])['limit'];
        $this->assertStringContainsString('1–100, default 20', $def['description']);
        $this->assertStringContainsString('1–100, default 20', $schema['description']);
        $check = new \ReflectionMethod(Tools::class, 'checkType');
        foreach ([1, 100] as $value) {
            $check->invoke($tools, 'limit', $value, $schema);
        }
        foreach ([0, 150, '20', 1.5] as $value) {
            try {
                $tools->call('list_messages', ['account' => 'alice@example.test', 'limit' => $value]);
                $this->fail('Invalid limit accepted');
            } catch (UserError $e) {
                $expected = is_int($value)
                    ? 'Invalid value for limit (expected integer between 1 and 100, received ' . $value . ')'
                    : 'Invalid value for limit (expected integer)';
                $this->assertSame($expected, $e->getMessage());
            }
        }
    }

    /** AI apps choose tools by these texts, and directories like Glama score them. */
    public function testEveryToolAndParameterIsDescribed(): void
    {
        $tools = (new \ReflectionClass(Tools::class))->newInstanceWithoutConstructor()->list();
        $names = array_column($tools, 'name');
        $check = function (string $path, array $schema) use (&$check): void {
            $this->assertNotSame('', $schema['description'] ?? '', $path . ' has no description');
            foreach ((array) ($schema['properties'] ?? $schema['items']['properties'] ?? []) as $k => $p) {
                $check($path . '.' . $k, $p);
            }
        };
        foreach ($tools as $t) {
            $check($t['name'], ['description' => $t['description']] + $t['inputSchema']);
            $others = array_filter($names, fn ($n) => $n !== $t['name'] && str_contains($t['description'], $n));
            $this->assertTrue($others !== [] || $t['name'] === 'list_accounts', $t['name'] . ' does not say which tool to use instead');
        }
        $this->assertFalse(array_column($tools, null, 'name')['list_accounts']['annotations']['openWorldHint']);
    }

    public function testOneSidedBoundsComeFromSchema(): void
    {
        $tools = (new \ReflectionClass(Tools::class))->newInstanceWithoutConstructor();
        $check = new \ReflectionMethod(Tools::class, 'checkType');
        foreach ([['minimum' => 0, 'value' => -1, 'expected' => 'at least 0'],
                  ['maximum' => 7, 'value' => 8, 'expected' => 'at most 7']] as $case) {
            try {
                $check->invoke($tools, 'offset', $case['value'], ['type' => 'integer'] + $case);
                $this->fail('Out-of-range integer accepted');
            } catch (UserError $e) {
                $this->assertSame('Invalid value for offset (expected integer ' . $case['expected'] . ', received ' . $case['value'] . ')', $e->getMessage());
            }
        }
    }
}
