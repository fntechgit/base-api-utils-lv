<?php namespace Libs\Utils\Doctrine;
/**
 * Copyright 2021 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\Mapping\DefaultQuoteStrategy;
use Doctrine\ORM\Mapping\QuoteStrategy;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;

/**
 * A set of rules for determining the physical column, alias and table quotes and automatically escape database reserved
 * keyword.
 *
 * Names behave as in Doctrine's DefaultQuoteStrategy (schemas kept, explicit quoting honoured, platform casing for
 * column aliases); in addition, a name that is a reserved keyword of the platform is quoted.
 */
class EscapingQuoteStrategy implements QuoteStrategy
{
    private DefaultQuoteStrategy $default_strategy;

    public function __construct()
    {
        $this->default_strategy = new DefaultQuoteStrategy();
    }

    /**
     * Quotes $name when the mapping asks for it or when it is a reserved keyword of the platform.
     */
    private function quote(string $name, bool $quoted, AbstractPlatform $platform): string
    {
        if ($quoted || $platform->getReservedKeywordsList()->isKeyword($name)) {
            return $platform->quoteSingleIdentifier($name);
        }

        return $name;
    }

    /**
     * Prefixes the schema, when there is one, quoting each part on its own.
     */
    private function qualify(?string $schema, bool $schema_quoted, string $name, bool $name_quoted, AbstractPlatform $platform): string
    {
        $name = $this->quote($name, $name_quoted, $platform);
        if ($schema === null || $schema === '') {
            return $name;
        }

        return $this->quote($schema, $schema_quoted, $platform) . '.' . $name;
    }

    /**
     * {@inheritdoc}
     */
    public function getColumnName($fieldName, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return $this->quote(
            $class->fieldMappings[$fieldName]['columnName'],
            isset($class->fieldMappings[$fieldName]['quoted']),
            $platform
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getTableName(ClassMetadata $class, AbstractPlatform $platform): string
    {
        // as in DefaultQuoteStrategy, an explicitly quoted table name quotes its schema too
        $quoted = isset($class->table['quoted']);

        return $this->qualify($class->table['schema'] ?? null, $quoted, $class->table['name'], $quoted, $platform);
    }

    /**
     * {@inheritdoc}
     */
    public function getSequenceName(array $definition, ClassMetadata $class, AbstractPlatform $platform): string
    {
        // a sequence name may carry its schema (audit.invoice_seq): each part is quoted on its own
        $quoted = isset($definition['quoted']);

        return implode('.', array_map(
            fn(string $part) => $this->quote($part, $quoted, $platform),
            explode('.', $definition['sequenceName'])
        ));
    }

    /**
     * {@inheritdoc}
     */
    public function getJoinColumnName(array|JoinColumnMapping $joinColumn, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return $this->quote($joinColumn['name'], isset($joinColumn['quoted']), $platform);
    }

    /**
     * {@inheritdoc}
     */
    public function getReferencedJoinColumnName(array|JoinColumnMapping $joinColumn, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return $this->quote($joinColumn['referencedColumnName'], isset($joinColumn['quoted']), $platform);
    }

    /**
     * {@inheritdoc}
     */
    public function getJoinTableName(array|ManyToManyOwningSideMapping $association, ClassMetadata $class, AbstractPlatform $platform): string
    {
        // as in DefaultQuoteStrategy, an explicitly quoted join table name does not quote its schema
        return $this->qualify(
            $association['joinTable']['schema'] ?? null,
            false,
            $association['joinTable']['name'],
            isset($association['joinTable']['quoted']),
            $platform
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getIdentifierColumnNames(ClassMetadata $class, AbstractPlatform $platform): array
    {
        $quotedColumnNames = array();

        foreach ($class->identifier as $fieldName) {
            if (isset($class->fieldMappings[$fieldName])) {
                $quotedColumnNames[] = $this->getColumnName($fieldName, $class, $platform);

                continue;
            }

            // Association defined as Id field
            $joinColumns            = $class->associationMappings[$fieldName]['joinColumns'];
            $assocQuotedColumnNames = array_map(
                fn($joinColumn) => $this->getJoinColumnName($joinColumn, $class, $platform),
                $joinColumns
            );

            $quotedColumnNames = array_merge($quotedColumnNames, $assocQuotedColumnNames);
        }

        return $quotedColumnNames;
    }

    /**
     * {@inheritdoc}
     */
    public function getColumnAlias($columnName, $counter, AbstractPlatform $platform, ClassMetadata|null $class = null): string
    {
        // column name and counter, trimmed to the platform's identifier length, only [A-Za-z0-9_],
        // prefixed with "_" if numeric, in the platform's result casing
        return $this->default_strategy->getColumnAlias($columnName, $counter, $platform, $class);
    }
}
