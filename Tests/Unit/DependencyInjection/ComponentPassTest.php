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
use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use CPSIT\ImportExportCore\Processor\SetValuesPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\PlainTarget;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\PrefixPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\ReplacingSetValuesPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\UntaggedPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\VersionedPreProcessor;
use PHPUnit\Framework\TestCase;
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
        $this->container->addCompilerPass(new ComponentPass());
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
            self::assertStringContainsString('"' . PrefixPreProcessor::class . '"', $exception->getMessage());
            self::assertStringContainsString('"' . UntaggedPreProcessor::class . '" (service "acme.other")', $exception->getMessage());
            self::assertStringContainsString('replace: true', $exception->getMessage());
        }
    }

    public function testReplaceOverridesRegisteredClassInAnyOrder(): void
    {
        $this->addService(ReplacingSetValuesPreProcessor::class);
        $this->addService(SetValuesPreProcessor::class);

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

    public function testDoesNothingWithoutRegistry(): void
    {
        $container = new ContainerBuilder();
        $container->register('acme.untagged', UntaggedPreProcessor::class)->addTag(ComponentPass::TAG);
        $container->addCompilerPass(new ComponentPass());

        $container->compile();

        self::assertFalse($container->has(ComponentRegistry::class));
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
