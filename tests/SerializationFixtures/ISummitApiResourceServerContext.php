<?php namespace Tests\SerializationFixtures;

use libs\oauth2\IBaseResourceServerContext;

/**
 * Redeclares the shared methods as summit-api's models\oauth2\IResourceServerContext does, which must
 * be able to extend the package interface.
 */
interface ISummitApiResourceServerContext extends IBaseResourceServerContext
{
    const UserId = 'user_id';

    public function getCurrentScope();

    public function getCurrentUserId();

    public function getApplicationType();

    public function setAuthorizationContext(array $auth_context);

    public function getCurrentUserEmail(): ?string;

    public function getCurrentUserGroups(): array;
}
