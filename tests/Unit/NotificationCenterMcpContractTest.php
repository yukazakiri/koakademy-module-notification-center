<?php

declare(strict_types=1);

use Modules\NotificationCenter\Jobs\SendBulkNotificationJob;
use Modules\NotificationCenter\Mcp\Tools\NotificationsBroadcastTool;

it('declares valid MCP metadata and permissions in module.json and suggests laravel/mcp', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string) file_get_contents($root.'/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require']['laravel/mcp'] ?? null)->toBeNull()
        ->and($composer['suggest']['laravel/mcp'] ?? null)->toBe('^1.0')
        ->and($manifest['permissions'] ?? [])->toContain('notifications.view', 'notifications.send')
        ->and($manifest['mcp']['prefix'] ?? null)->toBe('notifications')
        ->and($manifest['mcp']['skills'] ?? [])->toContain('resources/mcp/skills');
});

it('supports schoolId scoping on SendBulkNotificationJob and safe action URLs', function (): void {
    $job = new SendBulkNotificationJob(
        targetAudience: ['all_students'],
        channels: ['database'],
        title: 'Test',
        content: 'Body',
        schoolId: 42,
    );

    expect($job->schoolId)->toBe(42);

    if (! class_exists(Laravel\Mcp\Server\Tool::class)) {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Mcp/Tools/NotificationsBroadcastTool.php');
        expect($src)->toContain('function isSafeActionUrl')
            ->and($src)->toContain("in_array(\$scheme, ['http', 'https'], true)");

        return;
    }

    expect(NotificationsBroadcastTool::isSafeActionUrl('https://school.example.edu/notice'))->toBeTrue()
        ->and(NotificationsBroadcastTool::isSafeActionUrl('/students/dashboard'))->toBeTrue()
        ->and(NotificationsBroadcastTool::isSafeActionUrl('javascript:alert(1)'))->toBeFalse()
        ->and(NotificationsBroadcastTool::isSafeActionUrl('//evil.example.com/a'))->toBeFalse();
});

it('ships properly prefixed MCP tools, resources, prompts, and skills', function (): void {
    $root = dirname(__DIR__, 2);

    $tools = glob($root.'/app/Mcp/Tools/*.php') ?: [];
    expect($tools)->toHaveCount(2);
    foreach ($tools as $file) {
        $src = (string) file_get_contents($file);
        expect($src)->toMatch("/#\[Name\('notifications-[a-z0-9-]+'\)\]/")
            ->and($src)->toContain('AuthorizesModuleMcpRequests');
    }

    expect(is_file($root.'/app/Mcp/Resources/NotificationsTemplatesResource.php'))->toBeTrue()
        ->and(is_file($root.'/app/Mcp/Prompts/NotificationsBroadcastCampaignPrompt.php'))->toBeTrue()
        ->and(is_file($root.'/resources/mcp/skills/notification-broadcasts/SKILL.md'))->toBeTrue();
});
