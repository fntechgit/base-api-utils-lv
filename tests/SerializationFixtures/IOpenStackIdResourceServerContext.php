<?php namespace Tests\SerializationFixtures;

use libs\oauth2\IBaseResourceServerContext;

/**
 * Redeclares the shared methods as openstackid's OAuth2\IResourceServerContext does, with a return
 * type on getApplicationType, which must be able to extend the package interface.
 */
interface IOpenStackIdResourceServerContext extends IBaseResourceServerContext
{
    const UserId = 'user_id';

    public function getCurrentScope();

    public function setAuthorizationContext(array $auth_context);

    public function getApplicationType(): ?string;

    public function getCurrentUserEmail(): ?string;
}
