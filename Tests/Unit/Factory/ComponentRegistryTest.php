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

use CPSIT\ImportExportCore\Component\PreProcessor\PreProcessorInterface;
use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Exception\InvalidClassException;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Factory\ComponentIdentifier;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\BaseTarget;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\ExtendedTarget;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\IdentifiableSource;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\StrictSource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\FieldPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\InMemoryTarget;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\SetFieldPreProcessor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/Components.php';
require_once __DIR__ . '/../Service/Fixtures/Components.php';

class ComponentRegistryTest extends TestCase
{
    private ComponentRegistry $subject;

    protected function setUp(): void
    {
        $this->subject = new ComponentRegistry();
    }

    public function testResolvesRegisteredName(): void
    {
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);

        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class, 'array'));
        self::assertSame(['array' => IdentifiableSource::class], $this->subject->getRegistered(DataSourceInterface::class));
    }

    public function testNamesAreRegisteredPerInterface(): void
    {
        $this->subject->register(DataSourceInterface::class, 'foo', IdentifiableSource::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230004);

        $this->subject->resolve(PreProcessorInterface::class, 'foo');
    }

    public function testResolvesFullyQualifiedClassName(): void
    {
        self::assertSame(
            SetFieldPreProcessor::class,
            $this->subject->resolve(PreProcessorInterface::class, SetFieldPreProcessor::class)
        );
    }

    public function testResolvesDefaultWithoutName(): void
    {
        $this->subject->setDefault(DataSourceInterface::class, IdentifiableSource::class);

        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class));
        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class, ''));
    }

    public function testThrowsWithoutNameAndDefault(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230003);

        $this->subject->resolve(DataSourceInterface::class);
    }

    public function testThrowsForClassNotImplementingInterface(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230005);

        $this->subject->resolve(DataSourceInterface::class, SetFieldPreProcessor::class);
    }

    public function testRegisterRejectsClassNotImplementingInterface(): void
    {
        $this->expectException(InvalidClassException::class);
        $this->expectExceptionCode(1794230006);

        $this->subject->register(DataSourceInterface::class, 'foo', SetFieldPreProcessor::class);
    }

    public function testSetDefaultRejectsClassNotImplementingInterface(): void
    {
        $this->expectException(InvalidClassException::class);

        $this->subject->setDefault(DataSourceInterface::class, SetFieldPreProcessor::class);
    }

    public function testRegisterRejectsEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->subject->register(DataSourceInterface::class, '', IdentifiableSource::class);
    }

    public function testAcceptsDeprecatedClassForPipelineInterface(): void
    {
        $this->subject->register(Pipeline\PreProcessorInterface::class, 'setField', SetFieldPreProcessor::class);

        self::assertSame(SetFieldPreProcessor::class, $this->subject->resolve(Pipeline\PreProcessorInterface::class, 'setField'));
    }

    public function testResolvesRegisteredIdentifier(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class, 'source.array@1'));
    }

    public function testRegisterIgnoresSameClassTwice(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        self::assertSame(['source.array@1' => IdentifiableSource::class], $this->subject->getRegistered(DataSourceInterface::class));
    }

    public function testRegisterThrowsForDuplicateIdentifierWithOtherClass(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::DUPLICATE_NAME_EXCEPTION_CODE);

        $this->subject->register(DataSourceInterface::class, 'source.array@1', StrictSource::class);
    }

    public function testRegisterThrowsForDuplicateShortNameWithOtherClass(): void
    {
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::DUPLICATE_NAME_EXCEPTION_CODE);

        $this->subject->register(DataSourceInterface::class, 'array', StrictSource::class);
    }

    public function testRegisterKeepsFirstClassOnDuplicate(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        try {
            $this->subject->register(DataSourceInterface::class, 'source.array@1', StrictSource::class);
        } catch (InvalidArgumentException) {
        }

        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class, 'source.array@1'));
    }

    public function testReplaceOverridesIdentifierWithSubclass(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);

        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);

        self::assertSame(ExtendedTarget::class, $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));
    }

    public function testReplaceAcceptsAnyClassImplementingTheRole(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);

        $this->subject->replace(DataTargetInterface::class, 'target.database@1', InMemoryTarget::class);

        self::assertSame(InMemoryTarget::class, $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));
    }

    public function testReplaceRegistersNameNotRegisteredBefore(): void
    {
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);

        self::assertSame(ExtendedTarget::class, $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));
    }

    public function testReplaceRejectsClassNotImplementingRole(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);

        $this->expectException(InvalidClassException::class);
        $this->expectExceptionCode(1794230006);

        $this->subject->replace(DataTargetInterface::class, 'target.database@1', IdentifiableSource::class);
    }

    public function testReplaceKeepsDeprecation(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);
        $this->subject->deprecate(DataTargetInterface::class, 'target.database@1', 'target.database@2');
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);

        $messages = $this->collectDeprecations(fn () => $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));

        self::assertSame(['Component "target.database@1" is deprecated, use "target.database@2" instead.'], $messages);
    }

    public function testRegisterAfterReplaceKeepsReplacement(): void
    {
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);

        self::assertSame(ExtendedTarget::class, $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));
    }

    public function testRegisterAfterReplaceValidatesClass(): void
    {
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);

        $this->expectException(InvalidClassException::class);
        $this->expectExceptionCode(1794230006);

        $this->subject->register(DataTargetInterface::class, 'target.database@1', IdentifiableSource::class);
    }

    public function testRegisterAfterReplaceValidatesName(): void
    {
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::ROLE_MISMATCH_EXCEPTION_CODE);

        $this->subject->register(DataSourceInterface::class, 'target.database@1', IdentifiableSource::class);
    }

    public function testLastReplaceWins(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', ExtendedTarget::class);
        $this->subject->replace(DataTargetInterface::class, 'target.database@1', InMemoryTarget::class);

        self::assertSame(InMemoryTarget::class, $this->subject->resolve(DataTargetInterface::class, 'target.database@1'));
    }

    public function testReplaceRejectsInvalidIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentIdentifier::INVALID_IDENTIFIER_EXCEPTION_CODE);

        $this->subject->replace(DataTargetInterface::class, 'target.database', ExtendedTarget::class);
    }

    public function testReplaceRejectsIdentifierOfOtherRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::ROLE_MISMATCH_EXCEPTION_CODE);

        $this->subject->replace(DataTargetInterface::class, 'source.database@1', ExtendedTarget::class);
    }

    public function testNormalizesLeadingBackslashOfClassNames(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', '\\' . IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'array', '\\' . IdentifiableSource::class);
        $this->subject->setDefault(DataSourceInterface::class, '\\' . StrictSource::class);

        self::assertSame('source.array@1', $this->subject->identifierOf(DataSourceInterface::class, IdentifiableSource::class));
        self::assertSame(IdentifiableSource::class, $this->subject->resolve(DataSourceInterface::class, 'array'));
        self::assertSame(StrictSource::class, $this->subject->resolve(DataSourceInterface::class));
    }

    public function testIdentifierForDeprecatedComponentInterfaceIsRegisteredForPipelineInterface(): void
    {
        $this->subject->register(Pipeline\PreProcessorInterface::class, 'processor.set-field@1', SetFieldPreProcessor::class);

        self::assertSame(
            SetFieldPreProcessor::class,
            $this->subject->resolve(Pipeline\PreProcessorInterface::class, 'processor.set-field@1')
        );
    }

    public function testRegisterRejectsInvalidIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentIdentifier::INVALID_IDENTIFIER_EXCEPTION_CODE);

        $this->subject->register(DataSourceInterface::class, 'source.array', IdentifiableSource::class);
    }

    public function testRegisterRejectsIdentifierOfOtherRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::ROLE_MISMATCH_EXCEPTION_CODE);

        $this->subject->register(DataSourceInterface::class, 'target.array@1', IdentifiableSource::class);
    }

    public function testRegisterRejectsIdentifierForInterfaceWithoutRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::ROLE_MISMATCH_EXCEPTION_CODE);

        $this->subject->register(PreProcessorInterface::class, 'processor.set-field@1', SetFieldPreProcessor::class);
    }

    public function testDeprecatedIdentifierTriggersDeprecation(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->subject->deprecate(DataSourceInterface::class, 'source.array@1', 'source.array@2');

        $resolved = null;
        $messages = $this->collectDeprecations(function () use (&$resolved): void {
            $resolved = $this->subject->resolve(DataSourceInterface::class, 'source.array@1');
        });

        self::assertSame(IdentifiableSource::class, $resolved);
        self::assertSame(['Component "source.array@1" is deprecated, use "source.array@2" instead.'], $messages);
    }

    public function testDeprecationWithoutReplacement(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->subject->deprecate(DataSourceInterface::class, 'source.array@1');

        $messages = $this->collectDeprecations(fn () => $this->subject->resolve(DataSourceInterface::class, 'source.array@1'));

        self::assertSame(['Component "source.array@1" is deprecated.'], $messages);
    }

    public function testIdentifierWithoutDeprecationTriggersNothing(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        self::assertSame([], $this->collectDeprecations(fn () => $this->subject->resolve(DataSourceInterface::class, 'source.array@1')));
    }

    public function testDeprecatedShortNameTriggersDeprecation(): void
    {
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);
        $this->subject->deprecate(DataSourceInterface::class, 'array', 'source.array@1');

        $messages = $this->collectDeprecations(fn () => $this->subject->resolve(DataSourceInterface::class, 'array'));

        self::assertSame(['Component "array" is deprecated, use "source.array@1" instead.'], $messages);
    }

    public function testDeprecateThrowsForUnregisteredName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentRegistry::NOT_REGISTERED_EXCEPTION_CODE);

        $this->subject->deprecate(DataSourceInterface::class, 'source.array@1');
    }

    public function testUnregisteredIdentifierListsAvailableIdentifiers(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.b@1', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.a@1', StrictSource::class);
        $this->subject->register(DataSourceInterface::class, 'legacy', StrictSource::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::UNKNOWN_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage(
            'Component "source.c@1" is not registered for role "source" (task key "source"). Available identifiers: source.a@1, source.b@1.'
        );

        $this->subject->resolve(DataSourceInterface::class, 'source.c@1');
    }

    public function testUnregisteredIdentifierWithoutAvailableIdentifiers(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::UNKNOWN_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage('No identifiers are registered for role "source" (task key "source").');

        $this->subject->resolve(DataSourceInterface::class, 'source.c@1');
    }

    public function testIdentifierOfOtherRoleGivesHint(): void
    {
        $this->subject->register(DataTargetInterface::class, 'target.database@1', BaseTarget::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::REGISTERED_FOR_OTHER_ROLE_EXCEPTION_CODE);
        $this->expectExceptionMessage(
            'Component "target.database@1" is registered for role "target" (task key "target"), not for role "source" (task key "source").'
        );

        $this->subject->resolve(DataSourceInterface::class, 'target.database@1');
    }

    public function testUnregisteredIdentifierOfOtherRoleNamesRoleOfPrefix(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::UNKNOWN_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage(
            'Component "target.csv@1" is not registered for role "source" (task key "source"). '
            . 'The prefix "target" belongs to role "target" (task key "target").'
        );

        $this->subject->resolve(DataSourceInterface::class, 'target.csv@1');
    }

    public function testInvalidIdentifierFails(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::INVALID_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage('Available identifiers: source.array@1.');

        $this->subject->resolve(DataSourceInterface::class, 'source.array');
    }

    public function testClassNamesCanBeDisallowed(): void
    {
        $subject = new ComponentRegistry(allowClassNames: false);
        $subject->register(Pipeline\PreProcessorInterface::class, 'processor.field@1', FieldPreProcessor::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::CLASS_NAMES_NOT_ALLOWED_EXCEPTION_CODE);
        $this->expectExceptionMessage('Available identifiers: processor.field@1.');

        $subject->resolve(Pipeline\PreProcessorInterface::class, FieldPreProcessor::class);
    }

    public function testUnregisteredShortNameWithoutClassNamesListsShortNames(): void
    {
        $subject = new ComponentRegistry(allowClassNames: false);
        $subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $subject->register(DataSourceInterface::class, 'strict', StrictSource::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::CLASS_NAMES_NOT_ALLOWED_EXCEPTION_CODE);
        $this->expectExceptionMessage(
            'Component "strcit" is not registered for role "source" (task key "source") (class names are not allowed). '
            . 'Available identifiers: source.array@1. Available short names: strict.'
        );

        $subject->resolve(DataSourceInterface::class, 'strcit');
    }

    public function testEmptyNameWithoutClassNamesNeedsDefault(): void
    {
        $subject = new ComponentRegistry(allowClassNames: false);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1794230003);

        $subject->resolve(DataSourceInterface::class, '');
    }

    public function testRegisteredNamesAndDefaultsWorkWithoutClassNames(): void
    {
        $subject = new ComponentRegistry(allowClassNames: false);
        $subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $subject->register(DataSourceInterface::class, 'strict', StrictSource::class);
        $subject->setDefault(DataSourceInterface::class, IdentifiableSource::class);

        self::assertSame(IdentifiableSource::class, $subject->resolve(DataSourceInterface::class, 'source.array@1'));
        self::assertSame(StrictSource::class, $subject->resolve(DataSourceInterface::class, 'strict'));
        self::assertSame(IdentifiableSource::class, $subject->resolve(DataSourceInterface::class));
    }

    public function testIdentifierOfReturnsRegisteredIdentifier(): void
    {
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);

        self::assertSame('source.array@1', $this->subject->identifierOf(DataSourceInterface::class, IdentifiableSource::class));
        self::assertSame('source.array@1', $this->subject->identifierOf(DataSourceInterface::class, '\\' . IdentifiableSource::class));
    }

    public function testIdentifierOfPrefersCurrentHighestMajor(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.array@1', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.array@3', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.array@2', IdentifiableSource::class);
        $this->subject->deprecate(DataSourceInterface::class, 'source.array@3');

        self::assertSame('source.array@2', $this->subject->identifierOf(DataSourceInterface::class, IdentifiableSource::class));
    }

    public function testIdentifierOfSortsByNameAtSameMajor(): void
    {
        $this->subject->register(DataSourceInterface::class, 'source.b@1', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.acme.a@1', IdentifiableSource::class);

        self::assertSame('source.acme.a@1', $this->subject->identifierOf(DataSourceInterface::class, IdentifiableSource::class));
    }

    public function testIdentifierOfReturnsNullWithoutIdentifier(): void
    {
        $this->subject->register(DataSourceInterface::class, 'array', IdentifiableSource::class);
        $this->subject->register(DataSourceInterface::class, 'source.strict@1', StrictSource::class);

        self::assertNull($this->subject->identifierOf(DataSourceInterface::class, IdentifiableSource::class));
        self::assertNull($this->subject->identifierOf(DataTargetInterface::class, StrictSource::class));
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
