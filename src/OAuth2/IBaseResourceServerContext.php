<?php namespace libs\oauth2;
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
 * The part of the OAuth2 resource server context that summit-api and openstackid share. Each
 * application's own IResourceServerContext extends it, so the package can type against it.
 *
 * The methods keep the loosest signature of the two applications (no return type where one of them
 * declares none), so each application's interface can redeclare them with its own.
 */
interface IBaseResourceServerContext
{
    /**
     * @return array
     */
    public function getCurrentScope();

    /**
     * @return string|null
     */
    public function getCurrentAccessToken();

    /**
     * @return int
     */
    public function getCurrentAccessTokenLifetime();

    /**
     * @return string|null
     */
    public function getCurrentClientId();

    /**
     * @return int|null
     */
    public function getCurrentUserId();

    /**
     * @param array $auth_context
     * @return $this
     */
    public function setAuthorizationContext(array $auth_context);

    /**
     * @return string|null
     */
    public function getApplicationType();

    public function getCurrentUserEmail(): ?string;
}
