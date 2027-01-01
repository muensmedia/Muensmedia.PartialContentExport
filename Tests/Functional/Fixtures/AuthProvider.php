<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Feature\Security\Dto\UserId;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final class AuthProvider implements AuthProviderInterface
{
    public function getAuthenticatedUserId(): UserId
    {
        return UserId::forSystemUser();
    }

    public function getVisibilityConstraints(WorkspaceName $workspaceName): VisibilityConstraints
    {
        return VisibilityConstraints::createEmpty();
    }

    public function canReadNodesFromWorkspace(WorkspaceName $workspaceName): Privilege
    {
        return Privilege::granted('Not restricted by the test');
    }

    public function canExecuteCommand(CommandInterface $command): Privilege
    {
        return Privilege::granted('Not restricted by the test');
    }
}
