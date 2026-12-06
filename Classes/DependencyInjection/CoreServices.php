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

namespace CPSIT\ImportExportCore\DependencyInjection;

use CPSIT\ImportExportCore\Condition\ConditionEvaluator;
use CPSIT\ImportExportCore\Condition\ConditionEvaluatorInterface;
use CPSIT\ImportExportCore\Dbal\ConnectionProviderInterface;
use CPSIT\ImportExportCore\Dbal\ConnectionRegistry;
use CPSIT\ImportExportCore\Dbal\DataSourceDBAL;
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;
use CPSIT\ImportExportCore\Dbal\LookupPreProcessor;
use CPSIT\ImportExportCore\Dbal\RelationListPreProcessor;
use CPSIT\ImportExportCore\Expression\ExpressionEvaluator;
use CPSIT\ImportExportCore\Expression\ExpressionEvaluatorInterface;
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentFactoryInterface;
use CPSIT\ImportExportCore\Factory\ComponentIdentifierRegistryInterface;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\ComponentRegistryInterface;
use CPSIT\ImportExportCore\Factory\ContainerInstantiator;
use CPSIT\ImportExportCore\Factory\InstantiatorInterface;
use CPSIT\ImportExportCore\Factory\TransferSetFactory;
use CPSIT\ImportExportCore\Factory\TransferTaskFactory;
use CPSIT\ImportExportCore\File\DataSourceCSV;
use CPSIT\ImportExportCore\File\DataSourceXML;
use CPSIT\ImportExportCore\File\DataTargetCSV;
use CPSIT\ImportExportCore\File\ValidateXMLFinisher;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Persistence\DataTargetQueue;
use CPSIT\ImportExportCore\Persistence\NullDataSource;
use CPSIT\ImportExportCore\Persistence\NullDataTarget;
use CPSIT\ImportExportCore\Processor\AddArraysPreProcessor;
use CPSIT\ImportExportCore\Processor\CleanPreProcessor;
use CPSIT\ImportExportCore\Processor\EvaluateExpressionsPreProcessor;
use CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor;
use CPSIT\ImportExportCore\Processor\NotEmptyFilter;
use CPSIT\ImportExportCore\Processor\SetValuesPreProcessor;
use CPSIT\ImportExportCore\Processor\StringToTimePreProcessor;
use CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor;
use CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor;
use CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor;
use CPSIT\ImportExportCore\Processor\XMLMapperPreProcessor;
use CPSIT\ImportExportCore\Queue\ClaimAwareQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\ClaimReleasingQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;
use CPSIT\ImportExportCore\Schema\ComponentConfigurationValidatorInterface;
use CPSIT\ImportExportCore\Schema\ComponentSchemaRegistry;
use CPSIT\ImportExportCore\Schema\JsonSchemaConfigurationValidator;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor;
use CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor;
use CPSIT\ImportExportCore\State\Component\UnchangedRecordFilter;
use CPSIT\ImportExportCore\State\IdMapInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Service definitions of the core for a Symfony container.
 *
 * `configure()` defines:
 *
 * * the component registry (`ComponentRegistry`, also as
 *   `ComponentRegistryInterface` and `ComponentIdentifierRegistryInterface`),
 *   the component factory with a `ContainerInstantiator`, and the task and set
 *   factories, the expression and condition evaluators, and the
 *   `DataTransferProcessor` (autowired: ID map, condition evaluator, and
 *   event dispatcher and checkpoint store if the container has them; all
 *   public);
 * * the components of the core (`COMPONENTS`), public, not shared, autowired
 *   and autoconfigured, so that `#[AsComponent]` registers their
 *   identifiers;
 * * for services that components need, if the container does not define
 *   them: an empty `ConnectionRegistry` as `ConnectionProviderInterface`, and
 *   placeholders for `IdMapInterface` (`UnconfiguredIdMap`) and
 *   `QueueRepositoryInterface`/`ClaimAwareQueueRepositoryInterface`/
 *   `ClaimReleasingQueueRepositoryInterface` (`UnconfiguredQueueRepository`) that throw when they are used;
 * * the autoconfiguration of `#[AsComponent]`, the `CoreComponentTagPass`
 *   (priority 100) and the `ComponentPass` (priority 0).
 *
 * Definitions that exist already are kept. The parameter
 * `import_export.allow_class_names` (default true) is passed to the registry.
 *
 * The component factory validates the configurations of components against
 * their JSON schemas if the container has a
 * `ComponentConfigurationValidatorInterface` service, e.g. after
 * `enableConfigurationValidation()`.
 */
final class CoreServices
{
    public const string ALLOW_CLASS_NAMES_PARAMETER = 'import_export.allow_class_names';

    /**
     * The components of the core. Their identifiers are declared with
     * `#[AsComponent]` on the classes.
     *
     * @var list<class-string>
     */
    public const array COMPONENTS = [
        DataSourceDBAL::class,
        DataSourceCSV::class,
        DataSourceXML::class,
        DataSourceQueue::class,
        NullDataSource::class,
        UnchangedRecordFilter::class,
        NotEmptyFilter::class,
        TargetIdPreProcessor::class,
        ResolveReferencePreProcessor::class,
        RelationListPreProcessor::class,
        LookupPreProcessor::class,
        SetValuesPreProcessor::class,
        ValueRulesPreProcessor::class,
        CleanPreProcessor::class,
        UnsetEmptyFieldsPreProcessor::class,
        StringToTimePreProcessor::class,
        ImplodeArrayPreProcessor::class,
        AddArraysPreProcessor::class,
        EvaluateExpressionsPreProcessor::class,
        ValidateXMLPreProcessor::class,
        XMLMapperPreProcessor::class,
        DataTargetDBAL::class,
        DataTargetCSV::class,
        DataTargetQueue::class,
        NullDataTarget::class,
        ValidateXMLFinisher::class,
    ];

    public static function configure(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::ALLOW_CLASS_NAMES_PARAMETER)) {
            $container->setParameter(self::ALLOW_CLASS_NAMES_PARAMETER, true);
        }

        self::define($container, ComponentRegistry::class, ['%' . self::ALLOW_CLASS_NAMES_PARAMETER . '%']);
        self::alias($container, ComponentRegistryInterface::class, ComponentRegistry::class);
        self::alias($container, ComponentIdentifierRegistryInterface::class, ComponentRegistry::class);

        self::define($container, ContainerInstantiator::class, [new Reference('service_container')]);
        self::alias($container, InstantiatorInterface::class, ContainerInstantiator::class);

        self::define($container, ComponentFactory::class, [
            new Reference(ComponentRegistryInterface::class),
            new Reference(InstantiatorInterface::class),
            new Reference(ComponentConfigurationValidatorInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        self::alias($container, ComponentFactoryInterface::class, ComponentFactory::class);
        self::define($container, TransferTaskFactory::class, [new Reference(ComponentFactoryInterface::class)]);
        self::define($container, TransferSetFactory::class, [new Reference(TransferTaskFactory::class)]);

        self::define($container, ConnectionRegistry::class, []);
        self::alias($container, ConnectionProviderInterface::class, ConnectionRegistry::class);
        self::define($container, UnconfiguredIdMap::class, []);
        self::alias($container, IdMapInterface::class, UnconfiguredIdMap::class);
        self::define($container, UnconfiguredQueueRepository::class, []);
        self::alias($container, QueueRepositoryInterface::class, UnconfiguredQueueRepository::class);
        self::alias($container, ClaimAwareQueueRepositoryInterface::class, UnconfiguredQueueRepository::class);
        self::alias($container, ClaimReleasingQueueRepositoryInterface::class, UnconfiguredQueueRepository::class);

        self::define($container, ExpressionEvaluator::class, [], true);
        self::alias($container, ExpressionEvaluatorInterface::class, ExpressionEvaluator::class);
        self::define($container, ConditionEvaluator::class, [], true);
        self::alias($container, ConditionEvaluatorInterface::class, ConditionEvaluator::class);
        self::define($container, DataTransferProcessor::class, [], true);

        foreach (self::COMPONENTS as $className) {
            if ($container->has($className)) {
                continue;
            }
            $container->setDefinition($className, (new Definition($className))
                ->setAutowired(true)
                ->setAutoconfigured(true)
                ->setShared(false)
                ->setPublic(true));
        }

        ComponentPass::registerAttributeForAutoconfiguration($container);
        $container->addCompilerPass(new CoreComponentTagPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, CoreComponentTagPass::PRIORITY);
        $container->addCompilerPass(new ComponentPass());
    }

    /**
     * Enables the validation of component configurations against their JSON
     * schemas when tasks are created. Requires opis/json-schema.
     *
     * Defines the `ComponentSchemaRegistry` with the schemas of the core and
     * the `JsonSchemaConfigurationValidator` as
     * `ComponentConfigurationValidatorInterface`. Definitions that exist
     * already are kept. Add schemas of other components with method calls on
     * the registry definition, e.g. `addDirectory`.
     */
    public static function enableConfigurationValidation(ContainerBuilder $container): void
    {
        self::define($container, ComponentSchemaRegistry::class, []);
        self::define($container, JsonSchemaConfigurationValidator::class, [new Reference(ComponentSchemaRegistry::class)]);
        self::alias($container, ComponentConfigurationValidatorInterface::class, JsonSchemaConfigurationValidator::class);
    }

    /**
     * @param array<mixed> $arguments
     */
    private static function define(ContainerBuilder $container, string $id, array $arguments, bool $autowire = false): void
    {
        if ($container->has($id)) {
            return;
        }
        $container->setDefinition($id, (new Definition($id, $arguments))->setAutowired($autowire)->setPublic(true));
    }

    private static function alias(ContainerBuilder $container, string $alias, string $id): void
    {
        if ($container->has($alias)) {
            return;
        }
        $container->setAlias($alias, $id)->setPublic(true);
    }
}
