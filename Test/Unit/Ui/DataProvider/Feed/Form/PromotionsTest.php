<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Ui\DataProvider\Feed\Form;

use Magento\Framework\DataObject;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\SalesRule\Model\Rule;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Map;
use MageOS\ShoppingFeed\Ui\DataProvider\Feed\Form\Promotions;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class PromotionsTest extends TestCase
{
    public function testARuleIsChangedUntilItsSavedIdIsANewOne(): void
    {
        $provider = $this->getMockBuilder(Provider::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        (new \ReflectionProperty(Provider::class, 'map'))
            ->setValue($provider, new Map($this->createMock(SerializerInterface::class)));
        $promotions = new Promotions($provider, $this->createMock(Collection::class));
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData('config', new DataObject(['promotions_enabled' => '1']));
        $rules = [];
        foreach ([12 => 'Sale', 13 => 'Free shipping'] as $id => $name) {
            $rule = $this->getMockBuilder(Rule::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
            $rules[] = $rule->setData(['id' => $id, 'name' => $name]);
        }
        $feed->setData('messages', []);
        self::assertSame([], $promotions->changed($feed, $rules), 'A new feed has no settings and no messages.');

        $feed->setData('messages', ['promotion_changed' => ['PROMO_1_13', 'PROMO_1_99']]);
        $feed->getConfig()->setData('promotions_provider_widget', ['counter' => '1']);
        self::assertSame(['Free shipping'], $promotions->changed($feed, $rules));

        $feed->getConfig()->setData('promotions_enabled', '0');
        self::assertSame([], $promotions->changed($feed, $rules), 'No run updates the promotions any more.');
        $feed->getConfig()->setData('promotions_enabled', '1');

        $feed->getConfig()->setData('promotions_provider_widget', ['counter' => 2]);
        self::assertSame([], $promotions->changed($feed, $rules), 'The next run publishes new IDs.');
    }
}
