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

namespace CPSIT\ImportExportCore\Processor;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Expression\ExpressionEvaluator;
use CPSIT\ImportExportCore\Expression\ExpressionEvaluatorInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Sets fields of the record from expressions (Symfony ExpressionLanguage).
 *
 * The fields are evaluated in the configured order. Each expression gets the
 * variable `record`, which contains the values of fields set before.
 *
 * With the default `ExpressionEvaluator`, the expressions are parsed when the
 * configuration is set: a syntax error, an unknown variable or an unknown
 * function makes the configuration invalid (exception 1451659793, with the
 * error of the expression, code 1794172347, as previous exception). Errors
 * during the evaluation are reported when a record is processed. With a
 * custom `ExpressionEvaluatorInterface`, the expressions are not parsed in
 * advance; all errors are reported when a record is processed.
 *
 * Configuration:
 *
 * - `fields` (map of field => expression, required, not empty): the expressions
 */
#[AsComponent('processor.evaluate-expressions@1')]
final class EvaluateExpressionsPreProcessor implements PreProcessorInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    private const int ERROR_INVALID_CONFIGURATION = 1451659793;

    /**
     * Name of the variable with the record, in all expressions
     */
    private const string VARIABLE_RECORD = 'record';

    private readonly ExpressionEvaluatorInterface $expressionEvaluator;

    public function __construct(?ExpressionEvaluatorInterface $expressionEvaluator = null)
    {
        $this->expressionEvaluator = $expressionEvaluator ?? new ExpressionEvaluator();
    }

    public function isConfigurationValid(array $configuration): bool
    {
        try {
            $this->checkConfiguration($configuration);
        } catch (InvalidConfigurationException) {
            return false;
        }

        return true;
    }

    /**
     * @throws InvalidConfigurationException if the configuration is not valid
     */
    public function setConfiguration(array $configuration): void
    {
        $this->checkConfiguration($configuration);
        $this->configuration = $configuration;
    }

    public function process(array $record): array
    {
        /** @var array<string, string> $fields */
        $fields = $this->configuration['fields'];
        foreach ($fields as $field => $expression) {
            $record[$field] = $this->expressionEvaluator->evaluate($expression, [self::VARIABLE_RECORD => $record]);
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $configuration
     * @throws InvalidConfigurationException if the configuration is not valid
     */
    private function checkConfiguration(array $configuration): void
    {
        $fields = $configuration['fields'] ?? null;
        if (!\is_array($fields) || $fields === []) {
            throw self::createInvalidConfigurationException();
        }
        foreach ($fields as $field => $expression) {
            if (!\is_string($field) || !\is_string($expression) || trim($expression) === '') {
                throw self::createInvalidConfigurationException();
            }
        }
        if (!$this->expressionEvaluator instanceof ExpressionEvaluator) {
            return;
        }
        foreach ($fields as $expression) {
            try {
                $this->expressionEvaluator->parse($expression, [self::VARIABLE_RECORD]);
            } catch (InvalidConfigurationException $exception) {
                throw self::createInvalidConfigurationException($exception);
            }
        }
    }

    private static function createInvalidConfigurationException(
        ?InvalidConfigurationException $previous = null,
    ): InvalidConfigurationException {
        $message = 'Configuration for ' . self::class . ' is not valid.';
        if ($previous !== null) {
            $message .= ' ' . $previous->getMessage();
        }

        return new InvalidConfigurationException($message, self::ERROR_INVALID_CONFIGURATION, $previous);
    }
}
