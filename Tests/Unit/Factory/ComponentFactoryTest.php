<?php

declare(strict_types=1);

/*
 * This file is part of the package cpsit/import-export-core.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or (at
 * your option) any later version.
 *
 * For the full license information, please read the LICENSE file that was
 * distributed with this source code.
 */

namespace CPSIT\ImportExportCore\Tests\Unit\Factory;

use CPSIT\ImportExportCore\Component\ComponentInterface;
use CPSIT\ImportExportCore\Component\PreProcessor\PreProcessorInterface;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\InstantiatorInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Pipeline;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyPreProcessorAdapter;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\IdentifiableSource;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\PlainComponent;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\StrictSource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\SetFieldPreProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/Components.php';
require_once __DIR__ . '/../Service/Fixtures/Components.php';

class ComponentFactoryTest extends TestCase
{
    private ComponentRegistry $registry;
    private ComponentFactory $subject;

    protected function setUp(): void
    {
        $this->registry = new ComponentRegistry();
        $this->subject = new ComponentFactory($this->registry);
    }

    public function testCreatesComponentByShortName(): void
    {
        $this->registry->register(PreProcessorInterface::class, 'setField', SetFieldPreProcessor::class);

        $component = $this->subject->create(PreProcessorInterface::class, ['class' => 'setField', 'config' => ['field' => 'a']]);

        self::assertInstanceOf(SetFieldPreProcessor::class, $component);
        self::assertSame(['field' => 'a'], $component->getConfiguration());
    }

    public function testCreatesComponentByIdentifierInComponent(): void
    {
        $this->registry->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        $component = $this->subject->create(DataSourceInterface::class, ['component' => 'source.array@1', 'config' => ['a' => 1]]);

        self::assertInstanceOf(IdentifiableSource::class, $component);
        self::assertSame(['a' => 1], $component->getConfiguration());
    }

    public function testAcceptsClassNameInComponent(): void
    {
        $component = $this->subject->create(PreProcessorInterface::class, ['component' => SetFieldPreProcessor::class]);

        self::assertInstanceOf(SetFieldPreProcessor::class, $component);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unsetClassAndComponentProvider(): array
    {
        return [
            'both null' => [['class' => null, 'component' => null]],
            'both empty' => [['class' => '', 'component' => '']],
            'both false' => [['class' => false, 'component' => false]],
            'class false' => [['class' => false]],
            'component empty' => [['component' => '']],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('unsetClassAndComponentProvider')]
    public function testUsesDefaultClassIfClassAndComponentAreUnset(array $settings): void
    {
        $this->registry->setDefault(DataSourceInterface::class, IdentifiableSource::class);

        self::assertInstanceOf(IdentifiableSource::class, $this->subject->create(DataSourceInterface::class, $settings));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function oneOfClassAndComponentProvider(): array
    {
        return [
            'class null' => [['class' => null, 'component' => 'source.array@1']],
            'class empty' => [['class' => '', 'component' => 'source.array@1']],
            'class false' => [['class' => false, 'component' => 'source.array@1']],
            'component null' => [['class' => 'source.array@1', 'component' => null]],
            'component empty' => [['class' => 'source.array@1', 'component' => '']],
            'component false' => [['class' => 'source.array@1', 'component' => false]],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('oneOfClassAndComponentProvider')]
    public function testUsesTheKeyThatIsSet(array $settings): void
    {
        $this->registry->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->registry->setDefault(DataSourceInterface::class, StrictSource::class);

        self::assertInstanceOf(IdentifiableSource::class, $this->subject->create(DataSourceInterface::class, $settings));
    }

    public function testCreatesDeprecatedComponentRegisteredWithIdentifier(): void
    {
        $this->registry->register(Pipeline\PreProcessorInterface::class, 'processor.set-field@1', SetFieldPreProcessor::class);

        $component = $this->subject->create(Pipeline\PreProcessorInterface::class, ['component' => 'processor.set-field@1']);

        self::assertInstanceOf(LegacyPreProcessorAdapter::class, $component);
    }

    public function testNamesTaskIfClassAndComponentAreSet(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentFactory::CLASS_AND_COMPONENT_EXCEPTION_CODE);
        $this->expectExceptionMessage('in task "pages"');

        $this->subject->create(DataSourceInterface::class, ['class' => 'a', 'component' => 'b'], 'pages');
    }

    public function testCreatesComponentByClassName(): void
    {
        $component = $this->subject->create(PreProcessorInterface::class, ['class' => SetFieldPreProcessor::class]);

        self::assertInstanceOf(SetFieldPreProcessor::class, $component);
    }

    public function testUsesDefaultClass(): void
    {
        $this->registry->setDefault(DataSourceInterface::class, IdentifiableSource::class);

        self::assertInstanceOf(IdentifiableSource::class, $this->subject->create(DataSourceInterface::class, []));
    }

    public function testCreatesIndependentInstances(): void
    {
        $settings = ['class' => SetFieldPreProcessor::class];

        self::assertNotSame(
            $this->subject->create(PreProcessorInterface::class, $settings),
            $this->subject->create(PreProcessorInterface::class, $settings)
        );
    }

    public function testSetsIdentifier(): void
    {
        $source = $this->subject->create(DataSourceInterface::class, ['class' => IdentifiableSource::class, 'identifier' => 'legacy']);

        self::assertInstanceOf(IdentifiableSource::class, $source);
        self::assertSame('legacy', $source->getIdentifier());
    }

    public function testSetsEmptyConfigurationByDefault(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Missing option table.');

        $this->subject->create(DataSourceInterface::class, ['class' => StrictSource::class]);
    }

    public function testSetsConfigurationOnComponentsWithoutConfigurableInterface(): void
    {
        $source = $this->subject->create(DataSourceInterface::class, ['class' => StrictSource::class, 'config' => ['table' => 'tx_foo']]);

        self::assertInstanceOf(StrictSource::class, $source);
        self::assertSame(['table' => 'tx_foo'], $source->configuration);
    }

    public function testCreatesComponentWithoutConfiguration(): void
    {
        self::assertInstanceOf(
            PlainComponent::class,
            $this->subject->create(ComponentInterface::class, ['class' => PlainComponent::class])
        );
    }

    public function testUsesInstantiator(): void
    {
        $instance = new SetFieldPreProcessor();
        $instantiator = $this->createMock(InstantiatorInterface::class);
        $instantiator->expects(self::once())->method('instantiate')->with(SetFieldPreProcessor::class)->willReturn($instance);
        $subject = new ComponentFactory($this->registry, $instantiator);

        self::assertSame($instance, $subject->create(PreProcessorInterface::class, ['class' => SetFieldPreProcessor::class]));
    }

    public function testAddsTaskToResolveError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230004);
        $this->expectExceptionMessage('Task: import-news.');

        $this->subject->create(PreProcessorInterface::class, ['class' => 'unknown'], 'import-news');
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function invalidSettingsProvider(): array
    {
        return [
            'class not a string' => [['class' => 1], 1794230011],
            'component not a string' => [['component' => 1], 1794230011],
            'config not an array' => [['class' => IdentifiableSource::class, 'config' => 'foo'], 1794230012],
            'identifier not a string' => [['class' => IdentifiableSource::class, 'identifier' => 1], 1794230013],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('invalidSettingsProvider')]
    public function testThrowsForInvalidSettings(array $settings, int $code): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode($code);
        $this->expectExceptionMessage('in task "foo"');

        $this->subject->create(DataSourceInterface::class, $settings, 'foo');
    }

    public function testWrapsDeprecatedComponentForPipelineInterface(): void
    {
        $this->registry->register(Pipeline\PreProcessorInterface::class, 'setField', SetFieldPreProcessor::class);

        $component = $this->subject->create(Pipeline\PreProcessorInterface::class, ['class' => 'setField', 'config' => ['field' => 'a']]);

        self::assertInstanceOf(LegacyPreProcessorAdapter::class, $component);
        self::assertSame(['field' => 'a'], $component->getConfiguration());
    }

    public function testThrowsIfInstantiatorReturnsIncompatibleObject(): void
    {
        $instantiator = self::createStub(InstantiatorInterface::class);
        $instantiator->method('instantiate')->willReturn(new PlainComponent());
        $subject = new ComponentFactory($this->registry, $instantiator);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230014);

        $subject->create(PreProcessorInterface::class, ['class' => SetFieldPreProcessor::class]);
    }
}
