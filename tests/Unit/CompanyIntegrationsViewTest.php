<?php

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class);

function integrationsUser(string $role, ?int $organizationId = 1): User
{
    $user = new User(['name' => 'Integration viewer']);
    $user->id = 1;
    $user->setRelation('roles', new Collection([
        new Role(['name' => $role, 'guard_name' => 'web']),
    ]));
    $user->setRelation('employee', $organizationId === null
        ? null
        : new Employee(['organization_id' => $organizationId]));

    return $user;
}

test('company admins see monitoring without configuration or credential fields', function () {
    $this->actingAs(integrationsUser('admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->assertOk()
        ->assertSee('Data Warehouse Integration')
        ->assertSee('Run sync now')
        ->assertSee('Retry failed run')
        ->assertSee('Run History')
        ->assertSee('Not configured')
        ->assertSee('No sync runs yet.')
        ->assertDontSee('aria-label="Configuration"', false)
        ->assertDontSee('id="dw-host"', false)
        ->assertDontSee('id="dw-password"', false)
        ->assertDontSee('Preview as');
});

test('super admins also see all four setup steps and pending initial load', function () {
    $this->actingAs(integrationsUser('super-admin'));

    Volt::test('admin.account-settings.integrations.index')
        ->assertOk()
        ->assertSee('Monitoring')
        ->assertSee('1 Connection')
        ->assertSee('2 Schema')
        ->assertSee('3 Sync settings')
        ->assertSee('4 Test &amp; go live', false)
        ->assertSee('Pre-flight tests')
        ->assertSee('Initial load')
        ->assertSee('Not started')
        ->assertSee('Settings are not saved')
        ->assertDontSee('Integration is live')
        ->assertDontSee('Passed')
        ->assertDontSee('Healthy');
});

test('integration view rejects other roles and guests', function (?string $role) {
    if ($role !== null) {
        $this->actingAs(integrationsUser($role));
    }

    Volt::test('admin.account-settings.integrations.index')->assertForbidden();
})->with(['employee', 'supervisor', null]);

test('integration view requires an organization even for super admins', function () {
    $this->actingAs(integrationsUser('super-admin', null));

    Volt::test('admin.account-settings.integrations.index')->assertForbidden();
});

test('configuration is removed when a super admin loses that role', function () {
    $user = integrationsUser('super-admin');
    $this->actingAs($user);

    $component = Volt::test('admin.account-settings.integrations.index')
        ->assertSee('id="dw-host"', false);

    $user->setRelation('roles', new Collection([
        new Role(['name' => 'admin', 'guard_name' => 'web']),
    ]));

    $component->call('$refresh')
        ->assertOk()
        ->assertDontSee('id="dw-host"', false)
        ->assertDontSee('aria-label="Configuration"', false);
});

test('unimplemented agent actions and credential collection stay disabled', function () {
    $this->actingAs(integrationsUser('super-admin'));

    $html = Volt::test('admin.account-settings.integrations.index')->html();
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    foreach (['Run sync now', 'Retry failed run', 'Run tests', 'Start load', 'Activate'] as $label) {
        expect($xpath->query("//button[contains(normalize-space(.), '{$label}') and @disabled]")->length)->toBe(1);
    }

    expect($xpath->query('//input[@id="dw-password" and @disabled and not(@value)]')->length)->toBe(1)
        ->and($xpath->query('//input[@name="dw-connection-mode" and @value="vpn" and @checked and not(@disabled)]')->length)->toBe(1)
        ->and($xpath->query('//input[@name="dw-connection-mode" and @value!="vpn" and @disabled]')->length)->toBe(2)
        ->and($xpath->query('//*[@role="progressbar" and @aria-valuenow!="0"]')->length)->toBe(0);
});
