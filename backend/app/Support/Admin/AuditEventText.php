<?php

namespace App\Support\Admin;

/**
 * Audit actions as short sentences for the Overview ("Power schedule created"). The English sentences are keys of the Turkish runtime
 * translation. An action without a sentence here is shown by its stored key (the Audit logs page does the same), never guessed at.
 */
final class AuditEventText
{
    /** @var array<string,array{0:string,1:string}> action => [sentence, icon] */
    private const KNOWN = [
        'setup.completed' => ['Setup finished', 'circle-check'],
        'setup.production_ready.confirmed' => ['Marked ready for production', 'circle-check'],
        'sso.login' => ['Signed in with single sign-on', 'user'],
        'settings.organization.updated' => ['Organization settings changed', 'settings'],
        'power.schedule.create' => ['Power schedule created', 'power'],
        'power.schedule.update' => ['Power schedule changed', 'power'],
        'power.schedule.delete' => ['Power schedule deleted', 'power'],
        'backup.run' => ['Backup started', 'hard-drive'],
        'backup.failed' => ['Backup failed', 'triangle-alert'],
        'backup.verify' => ['Backup checked', 'hard-drive'],
        'backup.settings' => ['Backup settings changed', 'hard-drive'],
        'backup.drill' => ['Restore drill run', 'hard-drive'],
        'health_check.run' => ['Health check run', 'heart-pulse'],
        'health_check.settings.changed' => ['Health check settings changed', 'heart-pulse'],
        'code_signing.rotate.web' => ['Code signing key rotated', 'key-round'],
        'lockdown.kill_switch' => ['Kill switch changed', 'power'],
        'job.privileged.approved' => ['Privileged job approved', 'circle-check'],
        'job.privileged.rejected' => ['Privileged job rejected', 'circle-x'],
        'policy.privileged.approved' => ['Privileged policy approved', 'circle-check'],
        'policy.privileged.rejected' => ['Privileged policy rejected', 'circle-x'],
        'device.diagnose.requested' => ['PC diagnosis requested', 'activity'],
        'device.decommission.started' => ['PC removal started', 'monitor'],
        'device.decommission.completed' => ['PC removed', 'monitor'],
        'laps.revealed' => ['Local admin password shown', 'lock-keyhole'],
        'laps.rotated' => ['Local admin password rotated', 'lock-keyhole'],
        'relay.create' => ['Branch relay added', 'network'],
        'relay.enrol' => ['Branch relay enrolled', 'network'],
        'relay.enable' => ['Branch relay turned on', 'network'],
        'relay.disable' => ['Branch relay turned off', 'network'],
        'relay.revoke' => ['Branch relay revoked', 'network'],
        'remote.session.requested' => ['Remote session requested', 'monitor-up'],
        'remote.session.started' => ['Remote session started', 'monitor-up'],
        'remote.session.ended' => ['Remote session ended', 'monitor-up'],
        'ticket.create' => ['Help request opened', 'ticket'],
        'ticket.resolve' => ['Help request resolved', 'ticket'],
        'patch.run.create' => ['Update run created', 'refresh-cw'],
        'patch.run.approve' => ['Update run approved', 'refresh-cw'],
        'imaging.deploy.requested' => ['Image deployment requested', 'layers'],
        'imaging.deploy.done' => ['Image deployment finished', 'layers'],
        'printing.printer.created' => ['Printer added', 'printer'],
        'printing.profile.created' => ['Print profile created', 'printer'],
        'directory.user.created' => ['Directory user created', 'users'],
        'directory.group.created' => ['Directory group created', 'users'],
        'automation.workflow.published' => ['Automation workflow published', 'zap'],
        'agent_policy.published' => ['Agent policy published', 'shield-check'],
        'protection.release.activate' => ['Protection engine release activated', 'shield-check'],
        'protection.settings.update' => ['Protection settings changed', 'shield-check'],
        'device.enroll' => ['PC enrolled', 'monitor'],
        'protection.command.create' => ['Protection command sent', 'shield-check'],
        'protection.command.approved' => ['Protection command approved', 'shield-check'],
        'protection.release.create' => ['Protection engine release built', 'shield-check'],
        'autonomous.decision.generated' => ['Automatic decision recorded', 'activity'],
        'package.catalog.added' => ['Package added from the catalog', 'package'],
        'agent.update.push.web' => ['Agent update sent to PCs', 'download'],
        'agent.update.push.cli' => ['Agent update sent to PCs', 'download'],
        'agent.release.build.cli' => ['Agent build made', 'download'],
        'agent.release.autobuild.web' => ['Agent build made', 'download'],
        'agent.release.generate_installer.web' => ['Agent installer made', 'download'],
        'identity.logon.job.queued' => ['Sign-in setup sent to PCs', 'users'],
        'identity.lifecycle.preview' => ['Account changes previewed', 'users'],
        'profile.locale.update.web' => ['Interface language changed', 'user'],
        'policy.privileged.classification_changed' => ['Privileged policy setting changed', 'scroll-text'],
        'policy.privileged.dispatch_blocked' => ['Privileged policy held for approval', 'scroll-text'],
        'policy.assignment.create.web' => ['Policy assigned', 'scroll-text'],
        'gpo.create' => ['Group Policy object created', 'network'],
        'gpo.delete' => ['Group Policy object deleted', 'network'],
        'gpo.settings' => ['Group Policy settings changed', 'network'],
        'gpo.link' => ['Group Policy object linked', 'network'],
        'gpo.security_filter' => ['Group Policy security filter changed', 'network'],
        'gpo.wmi_filter_link' => ['Group Policy WMI filter changed', 'network'],
        'gpo.computer_move' => ['Computer moved to another OU', 'network'],
        'gpo.ou_create' => ['Organizational unit created', 'network'],
        'gpo.ou_delete' => ['Organizational unit deleted', 'network'],
        'gpo.setup.run' => ['Group Policy setup run', 'network'],
        'directory.sync.run' => ['Directory sync run', 'users'],
        'directory.ou.created' => ['Directory OU created', 'users'],
        'integration.updated' => ['Integration changed', 'settings'],
        'integration.tested' => ['Integration tested', 'settings'],
        'integration.enabled' => ['Integration turned on', 'settings'],
        'integration.disabled' => ['Integration turned off', 'settings'],
        'agent.uninstall.device.web' => ['Agent removed from a PC', 'monitor'],
        'identity.lifecycle.run' => ['Account lifecycle run', 'users'],
        'printing.printer.deleted' => ['Printer removed', 'printer'],
        'printing.profile.updated' => ['Print profile changed', 'printer'],
        'printing.profile.assigned' => ['Print profile assigned', 'printer'],
        'printing.profile.deleted' => ['Print profile deleted', 'printer'],
        'printing.capture.requested' => ['Printer options read from a PC', 'printer'],
        'printing.ticket.uploaded' => ['Print settings file uploaded', 'printer'],
        'printing.papercut_client.uploaded' => ['PaperCut client uploaded', 'printer'],
        'printing.papercut_client.deploy' => ['PaperCut client sent to PCs', 'printer'],
        'policy.create.web' => ['Policy created', 'scroll-text'],
        'policy.update.web' => ['Policy changed', 'scroll-text'],
        'policy.delete.web' => ['Policy deleted', 'scroll-text'],
        'policy.version.create.web' => ['Policy version created', 'scroll-text'],
        'policy.version.delete.web' => ['Policy version deleted', 'scroll-text'],
        'policy.assignment.delete.web' => ['Policy assignment removed', 'scroll-text'],
        'package.create.web' => ['Package created', 'package'],
        'package.delete.web' => ['Package deleted', 'package'],
        'package.version.create.web' => ['Package version added', 'package'],
        'package.deploy.web' => ['Package deployed', 'package'],
        'package.uninstall.device.web' => ['Package removed from a PC', 'package'],
        'group.package_assignment.add.web' => ['Package assigned to a group', 'package'],
        'group.package_assignment.remove.web' => ['Package removed from a group', 'package'],
        'group.policy_assignment.add.web' => ['Policy assigned to a group', 'scroll-text'],
        'power.schedule.create.confirmed' => ['Power schedule created', 'power'],
        'power.schedule.update.confirmed' => ['Power schedule changed', 'power'],
        'power.readiness.apply.confirmed' => ['Power settings applied to PCs', 'power'],
        'power.prepare.check' => ['PCs checked for wake support', 'power'],
        'power.prepare.apply' => ['PCs prepared for wake', 'power'],
        'power.run.wake' => ['PCs woken', 'power'],
        'power.run.shutdown' => ['PCs shut down', 'power'],
        'directory.users.exported' => ['Directory users exported', 'users'],
        'classroom.session.create' => ['Class session created', 'users'],
        'classroom.run.start' => ['Class session started', 'users'],
        'classroom.run.end' => ['Class session ended', 'users'],
        'job.create.web' => ['Job created', 'list-checks'],
        'device.reboot.web' => ['PC restart requested', 'monitor'],
        'device.update.web' => ['PC details changed', 'monitor'],
        'device.force_delete.web' => ['PC deleted', 'monitor'],
        'integration.created' => ['Integration added', 'settings'],
        'protection.native_install.confirmed' => ['Native Protection install confirmed', 'shield-check'],
        'code_signing.init.auto' => ['Code signing key created', 'key-round'],
        'setup.pki.server.issued' => ['Server certificate issued', 'key-round'],
        'settings.branding.update.web' => ['Branding changed', 'settings'],
        'remote.policy.updated' => ['Remote support settings changed', 'monitor-up'],
        'network.subnet.updated' => ['Network subnet changed', 'network'],
        'printing.assignment.created' => ['Printer assigned', 'printer'],
    ];

    /** The agent's own acknowledgements and results of job runs: left out of Recent activity (Latest job runs shows them). */
    public const AGENT_NOISE = ['job.ack', 'job.result'];

    /** Icon for an action that has no sentence: by the first part of its key. */
    private const PREFIX_ICONS = [
        'device' => 'monitor', 'devices' => 'monitor', 'job' => 'list-checks', 'policy' => 'scroll-text', 'package' => 'package', 'packages' => 'package',
        'backup' => 'hard-drive', 'power' => 'power', 'protection' => 'shield-check', 'relay' => 'network', 'directory' => 'users', 'identity' => 'users',
        'remote' => 'monitor-up', 'printing' => 'printer', 'imaging' => 'layers', 'setup' => 'settings', 'settings' => 'settings', 'mfa' => 'fingerprint',
    ];

    /** @return array{0:?string,1:string} [sentence or null, icon] */
    public static function describe(string $action): array
    {
        if (isset(self::KNOWN[$action])) {
            return self::KNOWN[$action];
        }
        $prefix = explode('.', $action)[0];

        return [null, self::PREFIX_ICONS[$prefix] ?? 'history'];
    }
}
