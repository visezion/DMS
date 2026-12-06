<?php

namespace App\Services\GroupPolicy;

use App\Integrations\Connectors\SambaAdConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Models\ConnectorInstance;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use App\Services\GroupPolicy\SambaTool\SambaToolTarget;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether the Group Policy module exists (an ENABLED Samba AD connection; otherwise menus are hidden, pages answer 404 and
 * nothing is scheduled) and whether DMS can change Group Policy: samba-tool must run, either on this server (Linux with the
 * Samba tools) or on a Linux host reached by SSH, with a Group Policy admin account. Viewing works with the connection's read
 * account.
 */
class GroupPolicyAvailability
{
    private const CHECK_OK_SECONDS = 600;
    private const CHECK_FAILED_SECONDS = 60;

    private ?ConnectorInstance $instance = null;
    private bool $looked = false;

    public function __construct(private readonly ConnectorManager $manager, private readonly SambaToolRunner $runner)
    {
    }

    public function instance(): ?ConnectorInstance
    {
        if (! $this->looked) {
            $this->instance = ConnectorInstance::query()->where('connector', 'samba_ad')->where('enabled', true)->orderBy('created_at')->first();
            $this->looked = true;
        }

        return $this->instance;
    }

    /** Forgets the remembered connection, so the next call reads it again (after DMS changed it). */
    public function refresh(): void
    {
        $this->instance = null;
        $this->looked = false;
    }

    public function enabled(): bool
    {
        return $this->instance() !== null;
    }

    public function context(): ?ConnectorContext
    {
        $instance = $this->instance();

        return $instance === null ? null : $this->manager->context($instance);
    }

    public function baseDn(): string
    {
        return trim((string) $this->context()?->config('base_dn'));
    }

    public function channel(): string
    {
        return trim((string) $this->context()?->config('gpo_channel')) === SambaToolTarget::SSH ? SambaToolTarget::SSH : SambaToolTarget::LOCAL;
    }

    public function management(): GpoCapability
    {
        $context = $this->context();
        if ($context === null) {
            return GpoCapability::unavailable(GpoCapability::MODULE_OFF);
        }
        $ssh = $this->channel() === SambaToolTarget::SSH;
        if (! $ssh && $this->serverIsWindows()) {
            return GpoCapability::unavailable(GpoCapability::WINDOWS_SERVER);
        }
        if (trim((string) $context->config('gpo_admin_user')) === '') {
            return GpoCapability::unavailable(GpoCapability::CREDENTIALS_MISSING);
        }
        if ($this->adminPassword() === '') {
            return GpoCapability::unavailable(GpoCapability::LOCKED);
        }
        if (! $this->configValid($context)) {
            return GpoCapability::unavailable(GpoCapability::CONFIG_INVALID);
        }
        if ($ssh && (trim((string) $context->config('ssh_user')) === '' || trim((string) $context->config('ssh_host_key_sha256')) === ''
            || ((string) $context->secret('ssh_private_key', '') === '' && (string) $context->secret('ssh_password', '') === ''))) {
            return GpoCapability::unavailable(GpoCapability::SSH_INCOMPLETE);
        }

        $target = $this->target();
        $key = $this->checkKey($target);
        $check = Cache::get($key);
        if (! is_array($check)) {
            try {
                $version = $this->runner->version($target);
                $check = $version !== null ? ['ok' => true, 'version' => $version] : ['ok' => false, 'reason' => GpoCapability::SAMBA_TOOL_MISSING, 'detail' => null];
            } catch (SambaToolException $e) {
                $check = ['ok' => false, 'reason' => GpoCapability::SSH_FAILED, 'detail' => $this->manager->scrub($this->instance(), $e->getMessage())];
            } catch (Throwable $e) {
                $check = ['ok' => false, 'reason' => $ssh ? GpoCapability::SSH_FAILED : GpoCapability::SAMBA_TOOL_MISSING, 'detail' => $ssh ? $this->manager->scrub($this->instance(), $e->getMessage()) : null];
            }
            Cache::put($key, $check, $check['ok'] ? self::CHECK_OK_SECONDS : self::CHECK_FAILED_SECONDS);
        }

        return $check['ok'] ? GpoCapability::available() : GpoCapability::unavailable($check['reason'], $check['detail'] ?? null);
    }

    /** The samba-tool version found by the last successful check, for the settings page. */
    public function toolVersion(): ?string
    {
        $context = $this->context();
        if ($context === null) {
            return null;
        }
        $check = Cache::get($this->checkKey($this->target()));

        return is_array($check) && ($check['ok'] ?? false) ? (string) $check['version'] : null;
    }

    /** Forgets the cached check, so the next management() looks again (after fixing the connection or installing samba-tool). */
    public function forgetChecks(): void
    {
        if ($this->context() !== null) {
            Cache::forget($this->checkKey($this->target()));
        }
    }

    /**
     * Where and as whom samba-tool runs. Only call after management() said it is available. The one-time automatic setup
     * passes the administrator's login instead of the Group Policy account.
     */
    public function target(?string $asUser = null, #[\SensitiveParameter] ?string $asPassword = null): SambaToolTarget
    {
        $context = $this->context() ?? throw new GpoUnavailableException(GpoCapability::unavailable(GpoCapability::MODULE_OFF)->message);
        $options = SambaAdConnector::connectionOptions($context);
        $sshHost = trim((string) $context->config('ssh_host'));

        return new SambaToolTarget(
            (string) $options['host'],
            strtoupper(trim((string) $context->config('netbios_domain'))),
            trim((string) $context->config('realm')),
            $asUser ?? trim((string) $context->config('gpo_admin_user')),
            $asPassword ?? $this->adminPassword(),
            $this->toolPath($context),
            max(10, (int) config('gpo.samba_tool_timeout', 60)),
            $this->channel(),
            $sshHost !== '' ? $sshHost : (string) $options['host'],
            $context->config('ssh_port') !== null ? (int) $context->config('ssh_port') : 22,
            trim((string) $context->config('ssh_user')),
            trim((string) $context->config('ssh_host_key_sha256')),
            (string) $context->secret('ssh_private_key', ''),
            (string) $context->secret('ssh_password', ''),
        );
    }

    /**
     * The Group Policy admin password: the stored one, or (unlock per session) the one this person typed in the last minutes.
     * Empty when neither exists.
     */
    public function adminPassword(): string
    {
        $context = $this->context();
        if ($context === null) {
            return '';
        }
        $stored = (string) $context->secret('gpo_admin_password', '');
        if ($stored !== '') {
            return $stored;
        }

        return (string) app(GpoSessionUnlock::class)->password((string) $this->instance()?->id);
    }

    /** True when the admin account is set but its password is not stored: changes need an unlock per session. */
    public function perSessionUnlock(): bool
    {
        $context = $this->context();

        return $context !== null && trim((string) $context->config('gpo_admin_user')) !== '' && (string) $context->secret('gpo_admin_password', '') === '';
    }

    private function checkKey(SambaToolTarget $target): string
    {
        return 'gpo.samba_tool_check.'.sha1(implode('|', [$this->instance()?->id, $target->channel, $target->toolPath, $target->sshHost, $target->sshPort, $target->sshUser, $target->sshHostKeySha256, $this->instance()?->updated_at]));
    }

    private function toolPath(ConnectorContext $context): string
    {
        $path = trim((string) $context->config('samba_tool_path'));

        return preg_match('#^(samba-tool|/[A-Za-z0-9._/-]*/samba-tool)$#', $path) === 1 ? $path : 'samba-tool';
    }

    private function configValid(ConnectorContext $context): bool
    {
        $options = SambaAdConnector::connectionOptions($context);

        return preg_match('/^[A-Za-z0-9.-]{1,253}$/', trim((string) $context->config('realm'))) === 1
            && preg_match('/^[A-Za-z0-9-]{1,15}$/', trim((string) $context->config('netbios_domain'))) === 1
            && preg_match('/^[A-Za-z0-9._$-]{1,104}$/', trim((string) $context->config('gpo_admin_user'))) === 1
            && SambaAdConnector::hostList((string) $options['host']) !== []
            && trim((string) $context->config('base_dn')) !== '';
    }

    protected function serverIsWindows(): bool
    {
        return (string) config('gpo.os_family', PHP_OS_FAMILY) === 'Windows';
    }
}
