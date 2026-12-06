<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Sms\Providers\LogSmsProvider;
use WP_UnitTestCase;

final class LogSmsProviderPrivacyTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
    }

    public function testTextLogStoresLengthAndOmitsIdentityAndContent(): void
    {
        $name = 'Nora-QZ-Private';
        $mobile = '09125550123';
        $text = 'Hello ' . $name . ', appointment code is RIVER-SECRET-47';
        $highWater = $this->latestLogId();
        $provider = new LogSmsProvider(App::op());

        $result = $provider->sendText([], $mobile, $text);
        self::assertMatchesRegularExpression('/\Alog-[a-f0-9]{8}\z/', $result['provider_ref']);
        $row = $this->latestSmsLog($highWater);
        self::assertIsArray($row);
        $context = json_decode((string) $row['context_json'], true);
        self::assertIsArray($context);
        $serialized = (string) $row['context_json'];
        self::assertStringNotContainsString($name, $serialized);
        self::assertStringNotContainsString($mobile, $serialized);
        self::assertStringNotContainsString($text, $serialized);
        self::assertArrayNotHasKey('to', $context);
        self::assertArrayNotHasKey('message', $context);
        self::assertSame(mb_strlen($text), $context['message_length'] ?? null);
    }

    public function testTemplateLogOmitsTemplateIdentityAndVariableValues(): void
    {
        $name = 'Mina-RX-Private';
        $template = 'visit_reminder_secret_template';
        $variables = ['patient_name' => $name, 'note' => 'LANTERN-SECRET-82'];
        $highWater = $this->latestLogId();
        $provider = new LogSmsProvider(App::op());

        $result = $provider->sendTemplate([], '09125550987', $template, $variables);
        self::assertMatchesRegularExpression('/\Alog-[a-f0-9]{8}\z/', $result['provider_ref']);
        $row = $this->latestSmsLog($highWater);
        self::assertIsArray($row);
        $context = json_decode((string) $row['context_json'], true);
        self::assertIsArray($context);
        $serialized = (string) $row['context_json'];
        foreach ([$name, $template, $variables['note'], '09125550987'] as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
        self::assertSame(mb_strlen((string) wp_json_encode($variables, JSON_UNESCAPED_UNICODE)), $context['message_length'] ?? null);
        self::assertArrayNotHasKey('variables', $context);
        self::assertArrayNotHasKey('template_id', $context);
        self::assertArrayNotHasKey('patient_name', $context);
        self::assertArrayNotHasKey('note', $context);
    }

    private function latestLogId(): int
    {
        return (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_operational_logs'));
    }

    /** @return array<string, mixed>|null */
    private function latestSmsLog(int $afterId): ?array
    {
        return App::db()->fetchRow(
            'SELECT id, message, context_json FROM ' . App::db()->table('cpms_operational_logs') .
            ' WHERE id > %d AND message = %s ORDER BY id DESC LIMIT 1',
            [$afterId, 'SMS_LOG_SENT']
        );
    }
}
