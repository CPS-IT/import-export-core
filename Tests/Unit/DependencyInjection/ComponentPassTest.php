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

namespace CPSIT\ImportExportCore\Tests\Unit\DependencyInjection;

use CPSIT\ImportExportCore\DependencyInjection\ComponentPass;
use CPSIT\ImportExportCore\DependencyInjection\CoreComponentTagPass;
use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use CPSIT\ImportExportCore\Processor\CleanPreProcessor;
use CPSIT\ImportExportCore\Processor\SetValuesPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\PlainTarget;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\PrefixPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\ReplacingSetValuesPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\UntaggedPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\VersionedPreProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require_once __DIR__ . '/Fixtures/Components.php';

class ComponentPassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->register(ComponentRegistry::class, ComponentRegistry::class)->setPublic(true);
        ComponentPass::registerAttributeForAutoconfiguration($this->container);
        self::addPasses($this->container);
    }

    public function testRegistersAutoconfiguredClassWithAttribute(): void
    {
        $this->addService(PrefixPreProcessor::class);

        self::assertSame(
            ['processor.acme.prefix@1' => PrefixPreProcessor::class],
            $this->compileRegistry()->getRegistered(PreProcessorInterface::class)
        );
    }

    public function testIgnoresAttributeOfServiceWithoutAutoconfiguration(): void
    {
        $this->container->register(PrefixPreProcessor::class, PrefixPreProcessor::class)->setPublic(true);

        self::assertSame([], $this->compileRegistry()->getRegistered(PreProcessorInterface::class));
    }

    public function testRegistersTaggedClassWithoutAttribute(): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1']);

        self::assertSame(
            UntaggedPreProcessor::class,
            $this->compileRegistry()->resolve(PreProcessorInterface::class, 'processor.acme.untagged@1')
        );
    }

    public function testRegistersRepeatedAttributeAndDeprecation(): void
    {
        $this->addService(VersionedPreProcessor::class);

        $registry = $this->compileRegistry();

        self::assertSame(
            ['processor.acme.versioned@1' => VersionedPreProcessor::class, 'processor.acme.versioned@2' => VersionedPreProcessor::class],
            $registry->getRegistered(PreProcessorInterface::class)
        );
        self::assertSame('processor.acme.versioned@2', $registry->identifierOf(PreProcessorInterface::class, VersionedPreProcessor::class));
        self::assertSame(
            ['Component "processor.acme.versioned@1" is deprecated, use "processor.acme.versioned@2" instead.'],
            $this->collectDeprecations(static fn () => $registry->resolve(PreProcessorInterface::class, 'processor.acme.versioned@1'))
        );
        self::assertSame(
            [],
            $this->collectDeprecations(static fn () => $registry->resolve(PreProcessorInterface::class, 'processor.acme.versioned@2'))
        );
    }

    public function testDeprecatedTagWithoutReplacement(): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => true]);

        $registry = $this->compileRegistry();

        self::assertSame(
            ['Component "processor.acme.old@1" is deprecated.'],
            $this->collectDeprecations(static fn () => $registry->resolve(PreProcessorInterface::class, 'processor.acme.old@1'))
        );
    }

    public function testSameClassTwiceIsRegisteredOnce(): void
    {
        $this->addService(PrefixPreProcessor::class);
        $this->container->register('acme.prefix', PrefixPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.prefix@1']);

        $this->container->compile();

        $calls = $this->container->getDefinition(ComponentRegistry::class)->getMethodCalls();
        self::assertCount(1, $calls);
        self::assertSame(['register', [PreProcessorInterface::class, 'processor.acme.prefix@1', PrefixPreProcessor::class]], $calls[0]);
    }

    public function testDuplicateIdentifierWithDifferentClassesFails(): void
    {
        $this->addService(PrefixPreProcessor::class);
        $this->container->register('acme.other', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.prefix@1']);

        try {
            $this->container->compile();
            self::fail('Expected an exception.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(ComponentPass::DUPLICATE_IDENTIFIER_EXCEPTION_CODE, $exception->getCode());
            self::assertStringContainsString('"processor.acme.prefix@1"', $exception->getMessage());
            self::assertStringContainsString('"' . PrefixPreProcessor::class . '" (service "' . PrefixPreProcessor::class . '")', $exception->getMessage());
            self::assertStringContainsString('"' . UntaggedPreProcessor::class . '" (service "acme.other")', $exception->getMessage());
            self::assertStringContainsString('replace: true', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{list<class-string>}>
     */
    public static function replaceOrderProvider(): iterable
    {
        yield 'replacement first' => [[ReplacingSetValuesPreProcessor::class, SetValuesPreProcessor::class]];
        yield 'replacement last' => [[SetValuesPreProcessor::class, ReplacingSetValuesPreProcessor::class]];
    }

    /**
     * @param list<class-string> $classNames
     */
    #[DataProvider('replaceOrderProvider')]
    public function testReplaceOverridesRegisteredClassInAnyOrder(array $classNames): void
    {
        foreach ($classNames as $className) {
            $this->addService($className);
        }

        $registry = $this->compileRegistry();

        self::assertSame(
            ReplacingSetValuesPreProcessor::class,
            $registry->resolve(PreProcessorInterface::class, 'processor.set-values@1')
        );
        $calls = $this->container->getDefinition(ComponentRegistry::class)->getMethodCalls();
        self::assertSame(['register', 'replace'], array_column($calls, 0));
    }

    public function testReplaceTagAttribute(): void
    {
        $this->addService(PrefixPreProcessor::class);
        $this->container->register('acme.other', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.prefix@1', 'replace' => true]);

        self::assertSame(
            UntaggedPreProcessor::class,
            $this->compileRegistry()->resolve(PreProcessorInterface::class, 'processor.acme.prefix@1')
        );
    }

    public function testSeveralReplacementsFail(): void
    {
        $this->addService(ReplacingSetValuesPreProcessor::class);
        $this->container->register('acme.other', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.set-values@1', 'replace' => true]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::DUPLICATE_REPLACEMENT_EXCEPTION_CODE);
        $this->expectExceptionMessage(ReplacingSetValuesPreProcessor::class);

        $this->container->compile();
    }

    public function testTagWithoutIdentifierFails(): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)->addTag(ComponentPass::TAG);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::MISSING_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage('Service "acme.untagged" has the tag "import_export.component" without the attribute "identifier".');

        $this->container->compile();
    }

    public function testInvalidIdentifierFails(): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'untagged']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::INVALID_IDENTIFIER_EXCEPTION_CODE);

        $this->container->compile();
    }

    public function testMissingClassFails(): void
    {
        $this->container->register('acme.missing', 'Acme\\Missing')
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.missing@1']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::MISSING_CLASS_EXCEPTION_CODE);

        $this->container->compile();
    }

    public function testIdentifierOfOtherRoleFails(): void
    {
        $this->container->register(PlainTarget::class, PlainTarget::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.target@1']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::ROLE_MISMATCH_EXCEPTION_CODE);
        $this->expectExceptionMessage('the prefix "processor" requires "' . PreProcessorInterface::class . '"');

        $this->container->compile();
    }

    public function testResolvesClassParameter(): void
    {
        $this->container->setParameter('acme.class', UntaggedPreProcessor::class);
        $this->container->register('acme.untagged', '%acme.class%')
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1']);

        self::assertSame(
            UntaggedPreProcessor::class,
            $this->compileRegistry()->resolve(PreProcessorInterface::class, 'processor.acme.untagged@1')
        );
    }

    public function testSkipsAbstractDefinition(): void
    {
        $this->container->register('acme.abstract', UntaggedPreProcessor::class)
            ->setAbstract(true)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1']);

        self::assertSame([], $this->compileRegistry()->getRegistered(PreProcessorInterface::class));
    }

    public function testDoesNothingWithoutRegistryAndTags(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.untagged', UntaggedPreProcessor::class);
        $container->addCompilerPass(new ComponentPass());

        $container->compile();

        self::assertFalse($container->has(ComponentRegistry::class));
    }

    public function testTaggedServicesWithoutRegistryFail(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1']);
        $container->addCompilerPass(new ComponentPass());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::MISSING_REGISTRY_EXCEPTION_CODE);
        $this->expectExceptionMessage('Services are tagged "import_export.component" (acme.untagged), but the container has no component registry');

        $container->compile();
    }

    public function testCustomRegistryIdWithDefaultPassFails(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.registry', ComponentRegistry::class)->setPublic(true);
        $container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class);
        self::addPasses($container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::MISSING_REGISTRY_EXCEPTION_CODE);
        $this->expectExceptionMessage('no component registry "' . ComponentRegistry::class . '"');

        $container->compile();
    }

    public function testDefaultPassUsesAliasOfRegistry(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.registry', ComponentRegistry::class)->setPublic(true);
        $container->setAlias(ComponentRegistry::class, 'acme.registry');
        $container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class);
        self::addPasses($container);

        $container->compile();
        $registry = $container->get('acme.registry');

        self::assertInstanceOf(ComponentRegistry::class, $registry);
        self::assertSame(
            ['processor.set-values@1' => SetValuesPreProcessor::class],
            $registry->getRegistered(PreProcessorInterface::class)
        );
    }

    public function testTagsCoreComponentWithoutAutoconfiguration(): void
    {
        $this->container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class)->setPublic(true);

        self::assertSame(
            ['processor.set-values@1' => SetValuesPreProcessor::class],
            $this->compileRegistry()->getRegistered(PreProcessorInterface::class)
        );
    }

    public function testComponentPassAloneDoesNotTagCoreComponentWithoutAutoconfiguration(): void
    {
        $container = new ContainerBuilder();
        $container->register(ComponentRegistry::class, ComponentRegistry::class)->setPublic(true);
        $container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class)->setPublic(true);
        $container->addCompilerPass(new ComponentPass());

        $container->compile();

        self::assertSame([], $container->getDefinition(ComponentRegistry::class)->getMethodCalls());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function autoconfigurationProvider(): iterable
    {
        yield 'autoconfigured' => [true];
        yield 'not autoconfigured' => [false];
    }

    #[DataProvider('autoconfigurationProvider')]
    public function testTagRemovedByPassBeforeComponentPassIsNotRestored(bool $autoconfigured): void
    {
        $this->container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class)
            ->setAutoconfigured($autoconfigured)
            ->setPublic(true);
        $this->container->register(CleanPreProcessor::class, CleanPreProcessor::class)
            ->setAutoconfigured($autoconfigured)
            ->setPublic(true);
        $this->container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(SetValuesPreProcessor::class)->clearTag(ComponentPass::TAG);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);

        self::assertSame(
            ['processor.clean@1' => CleanPreProcessor::class],
            $this->compileRegistry()->getRegistered(PreProcessorInterface::class)
        );
    }

    #[DataProvider('autoconfigurationProvider')]
    public function testIgnoresAttributesOfCoreDefinitionWithIgnoreTag(bool $autoconfigured): void
    {
        $this->container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class)
            ->setAutoconfigured($autoconfigured)
            ->addTag('container.ignore_attributes')
            ->setPublic(true);

        self::assertSame([], $this->compileRegistry()->getRegistered(PreProcessorInterface::class));
    }

    public function testRemovedCoreDefinitionIsNotRegistered(): void
    {
        $this->container->register(SetValuesPreProcessor::class, SetValuesPreProcessor::class)->setPublic(true);
        $this->container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->removeDefinition(SetValuesPreProcessor::class);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);

        self::assertSame([], $this->compileRegistry()->getRegistered(PreProcessorInterface::class));
    }

    public function testTagFromAttributesTagsGivenClasses(): void
    {
        $this->container->register(VersionedPreProcessor::class, VersionedPreProcessor::class)->setPublic(true);
        $this->container->register(PrefixPreProcessor::class, PrefixPreProcessor::class)->setAbstract(true);

        ComponentPass::tagFromAttributes($this->container, [VersionedPreProcessor::class, PrefixPreProcessor::class, UntaggedPreProcessor::class]);

        self::assertCount(2, $this->container->getDefinition(VersionedPreProcessor::class)->getTag(ComponentPass::TAG));
        self::assertFalse($this->container->getDefinition(PrefixPreProcessor::class)->hasTag(ComponentPass::TAG));
    }

    public function testResolvesClassOfChildDefinitionFromParent(): void
    {
        $this->container->register('acme.parent', UntaggedPreProcessor::class)->setAbstract(true);
        $this->container->setDefinition('acme.child', (new ChildDefinition('acme.parent'))
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1']));

        self::assertSame(
            ['processor.acme.untagged@1' => UntaggedPreProcessor::class],
            $this->compileRegistry()->getRegistered(PreProcessorInterface::class)
        );
    }

    public function testHandWrittenRegisterCallWithOtherClassFails(): void
    {
        $this->container->getDefinition(ComponentRegistry::class)
            ->addMethodCall('register', [PreProcessorInterface::class, 'processor.acme.prefix@1', UntaggedPreProcessor::class]);
        $this->addService(PrefixPreProcessor::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::DUPLICATE_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage(
            '"' . UntaggedPreProcessor::class . '" (a register() call on the registry definition "' . ComponentRegistry::class . '")'
        );

        $this->container->compile();
    }

    public function testHandWrittenRegisterCallWithSameClassIsNotRepeated(): void
    {
        $this->container->getDefinition(ComponentRegistry::class)
            ->addMethodCall('register', [PreProcessorInterface::class, 'processor.acme.prefix@1', PrefixPreProcessor::class])
            ->addMethodCall('register', [PreProcessorInterface::class, 'mapFields', UntaggedPreProcessor::class]);
        $this->addService(PrefixPreProcessor::class);

        $registry = $this->compileRegistry();

        self::assertCount(2, $this->container->getDefinition(ComponentRegistry::class)->getMethodCalls());
        self::assertSame(
            ['processor.acme.prefix@1' => PrefixPreProcessor::class, 'mapFields' => UntaggedPreProcessor::class],
            $registry->getRegistered(PreProcessorInterface::class)
        );
    }

    public function testHandWrittenReplaceCallAndReplaceTagFail(): void
    {
        $this->container->getDefinition(ComponentRegistry::class)
            ->addMethodCall('replace', [PreProcessorInterface::class, 'processor.set-values@1', UntaggedPreProcessor::class]);
        $this->addService(ReplacingSetValuesPreProcessor::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::DUPLICATE_REPLACEMENT_EXCEPTION_CODE);

        $this->container->compile();
    }

    public function testConflictingDeprecationsFail(): void
    {
        $this->container->register('acme.first', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => 'processor.acme.new@1']);
        $this->container->register('acme.second', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => 'processor.acme.other@1']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::CONFLICTING_DEPRECATION_EXCEPTION_CODE);
        $this->expectExceptionMessage('"processor.acme.new@1" and "processor.acme.other@1"');

        $this->container->compile();
    }

    public function testDeprecationWithReplacementWinsOverTrue(): void
    {
        $this->container->register('acme.first', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => true])
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => 'processor.acme.new@1']);

        $this->container->compile();

        $calls = $this->container->getDefinition(ComponentRegistry::class)->getMethodCalls();
        self::assertSame(['deprecate', [PreProcessorInterface::class, 'processor.acme.old@1', 'processor.acme.new@1']], $calls[1]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDeprecationProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'not an identifier' => ['newer'];
        yield 'integer' => [1];
    }

    #[DataProvider('invalidDeprecationProvider')]
    public function testInvalidDeprecationFails(mixed $deprecated): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.old@1', 'deprecated' => $deprecated]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::INVALID_DEPRECATION_EXCEPTION_CODE);

        $this->container->compile();
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function replaceValueProvider(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'string true' => ['true', true];
        yield 'string yes' => ['yes', true];
        yield 'string 0' => ['0', false];
        yield 'string false' => ['false', false];
    }

    #[DataProvider('replaceValueProvider')]
    public function testReplaceValues(mixed $replace, bool $expected): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1', 'replace' => $replace]);

        $this->container->compile();

        $calls = $this->container->getDefinition(ComponentRegistry::class)->getMethodCalls();
        self::assertSame($expected ? 'replace' : 'register', $calls[0][0]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidReplaceProvider(): iterable
    {
        yield 'string' => ['maybe'];
        yield 'integer' => [1];
    }

    #[DataProvider('invalidReplaceProvider')]
    public function testInvalidReplaceFails(mixed $replace): void
    {
        $this->container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag(ComponentPass::TAG, ['identifier' => 'processor.acme.untagged@1', 'replace' => $replace]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentPass::INVALID_REPLACE_EXCEPTION_CODE);

        $this->container->compile();
    }

    public function testUsesCustomRegistryIdAndTag(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.registry', ComponentRegistry::class)->setPublic(true);
        $container->register('acme.untagged', UntaggedPreProcessor::class)
            ->addTag('acme.component', ['identifier' => 'processor.acme.untagged@1']);
        $container->addCompilerPass(new ComponentPass('acme.registry', 'acme.component'));

        $container->compile();
        $registry = $container->get('acme.registry');

        self::assertInstanceOf(ComponentRegistry::class, $registry);
        self::assertSame(
            ['processor.acme.untagged@1' => UntaggedPreProcessor::class],
            $registry->getRegistered(PreProcessorInterface::class)
        );
    }

    private static function addPasses(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new CoreComponentTagPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, CoreComponentTagPass::PRIORITY);
        $container->addCompilerPass(new ComponentPass());
    }

    /**
     * @param class-string $className
     */
    private function addService(string $className): void
    {
        $this->container->register($className, $className)->setAutoconfigured(true)->setPublic(true);
    }

    private function compileRegistry(): ComponentRegistry
    {
        $this->container->compile();
        $registry = $this->container->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        return $registry;
    }

    /**
     * @return list<string>
     */
    private function collectDeprecations(callable $callable): array
    {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);
        try {
            $callable();
        } finally {
            restore_error_handler();
        }

        return $messages;
    }
}
