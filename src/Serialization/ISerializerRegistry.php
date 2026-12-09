<?php namespace Libs\ModelSerializers;

/**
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
 * Interface ISerializerRegistry
 * Resolves the serializer for a model. Each host application binds its own
 * registry to this interface in the container.
 * @package Libs\ModelSerializers
 */
interface ISerializerRegistry
{
    const SerializerType_Public = 'PUBLIC';

    /**
     * @param mixed $object
     * @param string $type
     * @return IModelSerializer|null
     */
    public function getSerializer($object, $type = self::SerializerType_Public);
}
