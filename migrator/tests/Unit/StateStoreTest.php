<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Unit;

use Cmk\Migrator\Model\Redirect;
use Cmk\Migrator\State\StateStore;
use PHPUnit\Framework\TestCase;

final class StateStoreTest extends TestCase
{
    private StateStore $s;

    protected function setUp(): void
    {
        $this->s = new StateStore(sys_get_temp_dir() . '/cmk-' . bin2hex(random_bytes(4)) . '/state.sqlite');
    }

    public function testChangeDetection(): void
    {
        $a = new Redirect('product:1', '/a.html', '/products/a');
        $h = StateStore::hash($a);
        self::assertFalse($this->s->unchanged('shopify', 'redirects', '1', $h));
        $this->s->record('shopify', 'redirects', '1', 'gid://1', $h);
        self::assertTrue($this->s->unchanged('shopify', 'redirects', '1', $h));
        self::assertFalse($this->s->unchanged('shopify', 'redirects', '1', StateStore::hash(new Redirect('product:1', '/a.html', '/products/b'))));
        self::assertFalse($this->s->unchanged('bigcommerce', 'redirects', '1', $h), 'targets are tracked separately');
    }

    public function testFailuresCountAttemptsAndClearOnSuccess(): void
    {
        $this->s->fail('shopify', 'orders', '9', 'first');
        $this->s->fail('shopify', 'orders', '9', 'second');
        self::assertSame([['entity' => 'orders', 'source_id' => '9', 'error' => 'second', 'attempts' => 2]], $this->s->failures('shopify'));
        $this->s->record('shopify', 'orders', '9', 'gid://9', 'h');
        self::assertSame([], $this->s->failures('shopify'));
        self::assertSame(['orders' => 1], $this->s->counts('shopify'));
    }

    public function testSkuIndex(): void
    {
        $this->s->recordSku('shopify', 'MJ01-S-Red', 'gid://p/1');
        self::assertSame('gid://p/1', $this->s->targetIdBySku('shopify', 'MJ01-S-Red'));
        self::assertNull($this->s->targetIdBySku('shopify', 'nope'));
    }
}
