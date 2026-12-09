<?php namespace Tests\SerializationFixtures;

final class FakeResourceServerContext implements IOpenStackIdResourceServerContext
{
    public function getCurrentScope()
    {
        return [];
    }

    public function getCurrentAccessToken()
    {
        return null;
    }

    public function getCurrentAccessTokenLifetime()
    {
        return 0;
    }

    public function getCurrentClientId()
    {
        return null;
    }

    public function getCurrentUserId()
    {
        return null;
    }

    public function setAuthorizationContext(array $auth_context)
    {
        return $this;
    }

    public function getApplicationType(): ?string
    {
        return null;
    }

    public function getCurrentUserEmail(): ?string
    {
        return null;
    }
}
