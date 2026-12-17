<?php namespace utils;
/*
 * Copyright 2026 OpenStack Foundation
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

/**
 * Class SQLRawFilterMapping
 *
 * Raw SQL counterpart of DoctrineFilterMapping: takes a condition carrying the
 * :operator and :value placeholders and renders it for Filter::toRawSQL, binding
 * each value as a named parameter instead of interpolating it.
 *
 * @package utils
 */
class SQLRawFilterMapping extends FilterMapping
{
    /**
     * @param string $condition must contain :value as a whole placeholder (:values or :value_x
     * do not count); a fixed condition is a SQLSwitchFilterMapping
     * @throws \InvalidArgumentException
     */
    public function __construct(string $condition)
    {
        if (!preg_match('/' . preg_quote(Filter::ValuePlaceholder, '/') . '(?![A-Za-z0-9_])/', $condition)) {
            throw new \InvalidArgumentException(
                sprintf("SQLRawFilterMapping condition must contain %s: %s", Filter::ValuePlaceholder, $condition)
            );
        }
        parent::__construct('', $condition);
    }

    /**
     * @param FilterElement $filter
     * @param array $bindings bindings already collected by the caller
     * @param int|null $param_idx number of the next parameter name, see FilterMapping::toRawSQL
     * @return string
     */
    public function toRawSQL(FilterElement $filter, array $bindings = [], ?int $param_idx = null): string
    {
        $this->bindings = [];
        $param_idx = $param_idx ?? count($bindings) + 1;

        $value = $filter->getValue();
        $operator = $filter->getOperator();

        if (!is_array($value)) {
            return $this->renderCondition(
                $value,
                is_array($operator) ? $operator[0] : $operator,
                $param_idx
            );
        }

        // each condition is parenthesized so that a condition holding its own OR keeps
        // its meaning when the values are joined with AND
        $conditions = [];
        foreach ($value as $idx => $v) {
            $conditions[] = '(' . $this->renderCondition(
                $v,
                is_array($operator) ? $operator[$idx] : $operator,
                $param_idx++
            ) . ')';
        }

        // no values, no condition: Filter::toRawSQL leaves an empty condition out
        if (empty($conditions)) return '';

        $same_field_op = $filter->getSameFieldOp() ?? Filter::MainOperatorOr;

        return '( ' . implode(sprintf(' %s ', $same_field_op), $conditions) . ' )';
    }

    /**
     * @param mixed $value
     * @param string $operator
     * @param int $param_idx
     * @return string
     */
    private function renderCondition($value, string $operator, int $param_idx): string
    {
        $param = sprintf(Filter::ParamPrefix, $param_idx);
        $this->bindings[$param] = $value;

        return str_replace(
            [Filter::OperatorPlaceholder, Filter::ValuePlaceholder],
            [$operator, ':' . $param],
            $this->where
        );
    }
}
