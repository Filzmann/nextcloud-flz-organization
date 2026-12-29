<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests;

use OCP\IAppConfig;
use OCP\IConfig;

final class FakeSystemConfig implements IConfig {
    /** @var array<string,string> */
    private array $values;

    public function __construct(array $values = ['timezone' => 'Europe/Berlin']) {
        $this->values = $values;
    }

    public function getSystemValueString(string $key, string $default = ''): string {
        return $this->values[$key] ?? $default;
    }
}

final class FakeAppConfig implements IAppConfig {
    /** @var array<string,string> */
    private array $values = [];

    public function getValueString(string $appId, string $key, string $default = '', bool $lazy = false): string {
        return $this->values[$appId . ':' . $key] ?? $default;
    }

    public function setValueString(string $appId, string $key, string $value, bool $lazy = false, int $sensitive = 0): bool {
        $this->values[$appId . ':' . $key] = $value;
        return true;
    }

    public function getValueBool(string $appId, string $key, bool $default = false, bool $lazy = false): bool {
        $raw = $this->values[$appId . ':' . $key] ?? null;
        if ($raw === null) {
            return $default;
        }
        return in_array($raw, ['1', 'true', 'yes'], true);
    }

    public function setValueBool(string $appId, string $key, bool $value, bool $lazy = false): bool {
        $this->values[$appId . ':' . $key] = $value ? '1' : '0';
        return true;
    }

    public function deleteKey(string $appId, string $key): bool {
        unset($this->values[$appId . ':' . $key]);
        return true;
    }

    public function has(string $appId, string $key): bool {
        return array_key_exists($appId . ':' . $key, $this->values);
    }

    public function inject(string $appId, string $key, string $value): void {
        $this->values[$appId . ':' . $key] = $value;
    }
}

/** Aufzeichnender Logger für Audit-/Fehler-Assertions. */
final class RecordingLogger implements \Psr\Log\LoggerInterface {
    /** @var list<array{level:string,message:string,context:array}> */
    public array $entries = [];

    private function record(string $level, string|\Stringable $message, array $context): void {
        $this->entries[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
    }

    public function emergency(string|\Stringable $message, array $context = []): void { $this->record('emergency', $message, $context); }
    public function alert(string|\Stringable $message, array $context = []): void { $this->record('alert', $message, $context); }
    public function critical(string|\Stringable $message, array $context = []): void { $this->record('critical', $message, $context); }
    public function error(string|\Stringable $message, array $context = []): void { $this->record('error', $message, $context); }
    public function warning(string|\Stringable $message, array $context = []): void { $this->record('warning', $message, $context); }
    public function notice(string|\Stringable $message, array $context = []): void { $this->record('notice', $message, $context); }
    public function info(string|\Stringable $message, array $context = []): void { $this->record('info', $message, $context); }
    public function debug(string|\Stringable $message, array $context = []): void { $this->record('debug', $message, $context); }
    public function log($level, string|\Stringable $message, array $context = []): void { $this->record((string)$level, $message, $context); }

    /** @return list<array{level:string,message:string,context:array}> */
    public function byLevel(string $level): array {
        return array_values(array_filter($this->entries, static fn(array $entry): bool => $entry['level'] === $level));
    }
}

/** Aufzeichnender Event-Dispatcher: protokolliert jedes dispatchTyped 1:1. */
final class RecordingEventDispatcher implements \OCP\EventDispatcher\IEventDispatcher {
    /** @var list<\OCP\EventDispatcher\Event> */
    public array $dispatched = [];
    public bool $throwOnDispatch = false;

    public function dispatchTyped(\OCP\EventDispatcher\Event $event): \OCP\EventDispatcher\Event {
        if ($this->throwOnDispatch) {
            throw new \RuntimeException('Event-Backend nicht erreichbar.');
        }
        $this->dispatched[] = $event;
        return $event;
    }
}

/** Event-Dispatcher mit echten Listener-Callbacks für Contract-Tests (fail-closed ohne Listener vs. aktiver Provider). */
final class ListenerEventDispatcher implements \OCP\EventDispatcher\IEventDispatcher {
    /** @var list<callable(object):void> */
    public array $listeners = [];

    public function dispatchTyped(\OCP\EventDispatcher\Event $event): \OCP\EventDispatcher\Event {
        foreach ($this->listeners as $listener) {
            $listener($event);
        }
        return $event;
    }
}

final class FakeTimeFactory implements \OCP\AppFramework\Utility\ITimeFactory {
    public function __construct(private int $time = 1768608000) {}
    public function getTime(): int { return $this->time; }
}

final class FakeUser implements \OCP\IUser {
    public string $displayName = '';
    public bool $deleted = false;
    public function __construct(
        private string $uid,
        private string $backend = 'Database',
        private bool $writable = true,
    ) {}
    public function getUID(): string { return $this->uid; }
    public function getBackendClassName(): ?string { return $this->backend; }
    public function canChangePassword(): bool { return $this->writable; }
    public function canChangeDisplayName(): bool { return $this->writable; }
    public function setPassword(string $password): bool { return $this->writable; }
    public function setDisplayName(string $displayName): bool { $this->displayName = $displayName; return $this->writable; }
    public function delete(): bool {
        if (!$this->writable || $this->deleted) {
            return false;
        }
        $this->deleted = true;
        return true;
    }
}

final class FakeGroup implements \OCP\IGroup {
    /** @var array<string,FakeUser> */
    public array $members = [];
    public bool $deleted = false;
    public string $displayName;
    public int $setDisplayNameCalls = 0;
    public function __construct(private string $gid, private bool $writable = true) { $this->displayName = $gid; }
    public function getGID(): string { return $this->gid; }
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $displayName): bool {
        if (!$this->writable) {
            return false;
        }
        $this->setDisplayNameCalls++;
        $this->displayName = $displayName;
        return true;
    }
    public function canAddUser(): bool { return $this->writable; }
    public function canRemoveUser(): bool { return $this->writable; }
    public function addUser(\OCP\IUser $user): void { $this->members[$user->getUID()] = $user; }
    public function removeUser(\OCP\IUser $user): void { unset($this->members[$user->getUID()]); }
    public function inGroup(\OCP\IUser $user): bool { return isset($this->members[$user->getUID()]); }
    public function getUsers(): array { return array_values($this->members); }
    public function delete(): bool {
        if (!$this->writable || $this->deleted) {
            return false;
        }
        $this->deleted = true;
        return true;
    }
}

/**
 * In-Memory-Gruppenmanager für Demo-/DPO-Tests: verwaltet Gruppen, Mitgliedschaften
 * und Admin-Flag; wirft auf Wunsch bei jedem Backend-Zugriff (Fail-closed-Szenario).
 */
final class FakeGroupManager implements \OCP\IGroupManager {
    /** @var array<string,FakeGroup> */
    public array $groups = [];
    /** @var array<string,list<string>> uid => gids */
    public array $memberships = [];
    /** @var array<string,bool> */
    public array $admins = [];
    public bool $throwOnAccess = false;

    public function __construct(array $groupIds = []) {
        foreach ($groupIds as $gid) {
            $this->groups[$gid] = new FakeGroup($gid);
        }
    }

    private function guard(): void {
        if ($this->throwOnAccess) {
            throw new \RuntimeException('Gruppen-Backend nicht erreichbar.');
        }
    }

    public function search(string $search = '', ?int $limit = null, ?int $offset = null): array {
        $this->guard();
        return array_values($this->groups);
    }

    public function groupExists(string $gid): bool {
        $this->guard();
        return isset($this->groups[$gid]);
    }

    public function getUserGroupIds(\OCP\IUser $user): array {
        $this->guard();
        return $this->memberships[$user->getUID()] ?? [];
    }

    public function get(string $gid): ?\OCP\IGroup {
        $this->guard();
        return $this->groups[$gid] ?? null;
    }

    public function createGroup(string $gid): ?\OCP\IGroup {
        $this->guard();
        if (isset($this->groups[$gid])) {
            return null;
        }
        return $this->groups[$gid] = new FakeGroup($gid);
    }

    public function isAdmin(string $uid): bool {
        $this->guard();
        return $this->admins[$uid] ?? false;
    }

    public function addMembership(string $uid, string $gid): void {
        $this->memberships[$uid][] = $gid;
        if (isset($this->groups[$gid])) {
            $this->groups[$gid]->members[$uid] = new FakeUser($uid);
        }
    }
}

final class FakeUserManager implements \OCP\IUserManager {
    /** @var array<string,FakeUser> */
    public array $users = [];

    public function get(string $uid): ?\OCP\IUser {
        $user = $this->users[$uid] ?? null;
        if ($user !== null && $user->deleted) {
            return null;
        }
        return $user;
    }

    /** Anzahl der nicht gelöschten Konten. */
    public function countActive(): int {
        return count(array_filter($this->users, static fn(FakeUser $user): bool => !$user->deleted));
    }

    public function createUser(string $uid, string $password): ?\OCP\IUser {
        if (isset($this->users[$uid])) {
            return null;
        }
        return $this->users[$uid] = new FakeUser($uid);
    }
}

final class FakeUserSession implements \OCP\IUserSession {
    public function __construct(private ?\OCP\IUser $user) {}
    public function getUser(): ?\OCP\IUser { return $this->user; }
}


final class FakeAppManager implements \OCP\App\IAppManager {
    public function __construct(private string $version = '0.1.12') {}
    public function getAppVersion(string $appId, bool $useCache = true): string {
        return $this->version;
    }
}

final class FakeUrlGenerator implements \OCP\IURLGenerator {
    public function linkToRoute(string $routeName, array $arguments = []): string {
        return '/apps/flz_organization/route/' . $routeName;
    }
    public function linkToRouteAbsolute(string $routeName, array $arguments = []): string {
        return 'https://example.test/apps/flz_organization/route/' . $routeName;
    }
    public function linkToOCSRouteAbsolute(string $routeName, array $arguments = []): string {
        return 'https://example.test/ocs/v2.php/' . $routeName;
    }
    public function linkTo(string $app, string $file, array $args = []): string {
        return '/apps/' . $app . '/' . $file;
    }
    public function imagePath(string $app, string $image): string {
        return '/apps/' . $app . '/img/' . $image;
    }
    public function getAbsoluteURL(string $url): string {
        return 'https://example.test' . $url;
    }
    public function linkToDocs(string $key): string {
        return 'https://docs.example.test/' . $key;
    }
    public function linkToDefaultPageUrl(): string {
        return '/apps/dashboard/';
    }
    public function getBaseUrl(): string {
        return 'https://example.test';
    }
    public function getWebroot(): string {
        return '';
    }
    public function linkToRemote(string $service, string $path = ''): string {
        return 'https://example.test/remote/' . $service . $path;
    }
    public function getLogoutUrl(): string {
        return '/logout';
    }
}
