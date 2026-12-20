<?php

declare(strict_types=1);

namespace Modules\NotificationCenter\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\NotificationCenter\Services\NotificationTemplateService;

#[Name('notification-center-templates')]
#[Uri('module://notification-center/templates')]
#[MimeType('application/json')]
#[Description('Catalog of available NotificationCenter broadcast templates and their metadata (Admin only).')]
final class NotificationsTemplatesResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['notifications.view', 'notifications.send']);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['notifications.view', 'notifications.send'], 'You are not permitted to view notification templates.');

        $templates = app(NotificationTemplateService::class)->getAllTemplatesInfo();

        return Response::text((string) json_encode([
            'count' => count($templates),
            'templates' => $templates,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
