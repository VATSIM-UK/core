<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Services\Training\MentorPermissionService;
use Illuminate\Database\Seeder;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // Clear cached roles and permissions
        app()['cache']->forget('spatie.permission.cache');

        // Add Privacc Role and Normal Member
        $privacc = Role::firstOrCreate(['name' => 'privacc', 'guard_name' => 'web', 'default' => false]);
        $member = Role::firstOrCreate(['name' => 'member', 'guard_name' => 'web', 'default' => true]);

        // Create ATC Examiner Roles
        $obsExaminer = Role::firstOrCreate(['name' => 'ATC Examiner (OBS)', 'guard_name' => 'web', 'default' => false]);
        $twrExaminer = Role::firstOrCreate(['name' => 'ATC Examiner (TWR)', 'guard_name' => 'web', 'default' => false]);
        $appExaminer = Role::firstOrCreate(['name' => 'ATC Examiner (APP)', 'guard_name' => 'web', 'default' => false]);
        $ctrExaminer = Role::firstOrCreate(['name' => 'ATC Examiner (CTR)', 'guard_name' => 'web', 'default' => false]);

        $pilotExaminer = Role::firstOrCreate(['name' => 'Pilot Examiner (P1)', 'guard_name' => 'web', 'default' => false]);
        $pilotExaminer = Role::firstOrCreate(['name' => 'Pilot Examiner (P2)', 'guard_name' => 'web', 'default' => false]);
        $pilotExaminer = Role::firstOrCreate(['name' => 'Pilot Examiner (P3)', 'guard_name' => 'web', 'default' => false]);

        foreach (MentorPermissionService::ATC_CATEGORY_ROLE_MAP as $mentorRole) {
            Role::firstOrCreate(['name' => $mentorRole, 'guard_name' => 'web', 'default' => false]);
        }

        foreach (MentorPermissionService::PILOT_CATEGORY_ROLE_MAP as $mentorRole) {
            Role::firstOrCreate(['name' => $mentorRole, 'guard_name' => 'web', 'default' => false]);
        }

        foreach (MentorPermissionService::ATC_STUDENT_CATEGORY_ROLE_MAP as $studentRole) {
            Role::firstOrCreate(['name' => $studentRole, 'guard_name' => 'web', 'default' => false]);
        }

        foreach (MentorPermissionService::PILOT_STUDENT_CATEGORY_ROLE_MAP as $studentRole) {
            Role::firstOrCreate(['name' => $studentRole, 'guard_name' => 'web', 'default' => false]);
        }

        Role::firstOrCreate(['name' => 'P3 Mentor', 'guard_name' => 'web', 'default' => false]);

        // Add All Permissions
        $permissions = [
            app()->isProduction() ? null : '*',

            // Admin Access Permissions
            'admin.access',
            'horizon.access',
            'telescope.access',
            'log-viewer.access',

            // Training Panel Permissions
            'training.*',
            'training.access',
            'training.beta',
            'training.exams.access',
            'training.exams.setup',
            'training.exams.conduct.*',
            'training.exams.conduct.obs',
            'training.exams.conduct.twr',
            'training.exams.conduct.app',
            'training.exams.conduct.ctr',
            'training.exams.conduct.p1',
            'training.exams.conduct.p2',
            'training.exams.conduct.p3',
            'training.exams.override-result',
            'training.exams.request.remove',
            'training.exams.view-upcoming.*',
            'training.exams.view-upcoming.atc',
            'training.exams.view-upcoming.pilot',
            'training.theory.access',
            'training.theory.view.*',
            'training.theory.view.obs',
            'training.theory.view.twr',
            'training.theory.view.app',
            'training.theory.view.ctr',
            'training.theory.manage.*',
            'training.theory.manage.obs',
            'training.theory.manage.twr',
            'training.theory.manage.app',
            'training.theory.manage.ctr',
            'training.examiners.view.*',
            'training.examiners.view.atc',
            'training.examiners.view.pilot',
            'training.examiners.manage.*',
            'training.examiners.manage.atc',
            'training.examiners.manage.pilot',

            'training.mentors.view.*',
            'training.mentors.view.atc',
            'training.mentors.view.pilot',
            'training.mentors.manage.*',
            'training.mentors.manage.atc',
            'training.mentors.manage.pilot',

            'training.mentoring.view.*',
            'training.mentoring.sessions.*',
            'training.mentoring.sessions.reallocate.*',
            'training.mentoring.reports.view-all',

            'training.statistics.view.*',
            'training.statistics.view.atc',

            // Seminar Permissions
            'training.seminars.view.*',
            'training.seminars.view.atc',
            'training.seminars.view.pilot',
            'training.seminars.manage.*',
            'training.seminars.manage.atc',
            'training.seminars.manage.pilot',

            // Waiting List Permissions
            'training.waiting-lists.access',
            'training.waiting-lists.view.*',
            'training.waiting-lists.view.atc',
            'training.waiting-lists.view.pilot',
            'training.waiting-lists.add-accounts.*',
            'training.waiting-lists.add-accounts.atc',
            'training.waiting-lists.add-accounts.pilot',
            'training.waiting-lists.add-accounts-admin.*',
            'training.waiting-lists.update-accounts.*',
            'training.waiting-lists.update-accounts.atc',
            'training.waiting-lists.update-accounts.pilot',
            'training.waiting-lists.remove-accounts.*',
            'training.waiting-lists.remove-accounts.atc',
            'training.waiting-lists.remove-accounts.pilot',
            'training.waiting-lists.training-place.offer.*',
            'training.waiting-lists.training-place.offer.atc',
            'training.waiting-lists.training-place.offer.pilot',
            'training.waiting-lists.training-place.view-offer.*',
            'training.waiting-lists.training-place.view-offer.atc',
            'training.waiting-lists.training-place.view-offer.pilot',
            'training.waiting-lists.training-place.rescind-offer.*',
            'training.waiting-lists.training-place.rescind-offer.atc',
            'training.waiting-lists.training-place.rescind-offer.pilot',
            'training.waiting-lists.add-flags.*',
            'training.waiting-lists.delete.*',
            'training.waiting-lists.delete.atc',
            'training.waiting-lists.delete.pilot',
            'training.waiting-lists.create',
            'training.waiting-lists.admin.*',
            'training.waiting-lists.admin.atc',
            'training.waiting-lists.admin.pilot',

            // Training Places Permissions
            'training.training-places.view.*',
            'training.training-places.view.atc',
            'training.training-places.view.pilot',
            'training.training-places.manual-setup',
            'training.training-places.manual-setup.atc',
            'training.training-places.manual-setup.pilot',
            'training.training-places.create-adhoc',
            'training.training-places.create-adhoc.atc',
            'training.training-places.create-adhoc.pilot',
            'training.training-places.revoke.*',
            'training.training-places.restore.*',
            'training.training-places.loas.create.*',
            'training.training-places.loas.end-early.*',
            'training.training-places.availability-warnings.delete',
            'training.shutdowns.manage.*',
            'training.shutdowns.manage.atc',
            'training.shutdowns.manage.pilot',

            // Account Permissions
            'account.self',
            'account.view-insensitive.*',
            'account.view-sensitive.*',
            'account.edit-basic-details.*',
            'account.reset-two-factor.*',
            'account.unlink-discord.*',
            'account.impersonate.*',
            'account.edit-roles.*',
            'account.edit-notes.*',
            'account.ban.create',
            'account.ban.edit.*',
            'account.ban.repeal.*',
            'account.note.create',
            'account.qualification.manual-upgrade.atc',

            // Permissions & Access Permissions
            'permission.view.*',
            'permission.create',
            'permission.edit.*',
            'permission.delete.*',
            'role.view.*',
            'role.create',
            'role.edit.*',
            'role.delete.*',
            'role.manage-delegates.*',
            'role.sync-discord.*',

            // Visit Transfer System Permissions
            'vt.access',
            'vt.facility.view.*',
            'vt.facility.create',
            'vt.facility.update.*',
            'vt.application.view.*',
            'vt.application.accept.*',
            'vt.application.reject.*',
            'vt.application.complete.*',
            'vt.application.cancel.*',
            'vt.status.revoke',
            'vt.status.grant.manual',
            'vt.removal.view.*',
            'vt.application.modify.*',

            // // Feedback System Permissions
            'feedback.access',
            'feedback.view-submitter',
            'feedback.view-own',
            'feedback.view-sensitive',
            'feedback.view-type.*',
            'feedback.view-type.atc',
            'feedback.view-type.atc-mentor',
            'feedback.view-type.pilot',
            'feedback.view-type.group',
            'feedback.action',
            // 'feedback.form.create',
            // 'feedback.form.configure.*',

            // // Endorsement System Permissions
            // 'atc.endorsement.access',

            // Operations System Permissions
            'operations.access',
            'operations.positions',

            // Event System Permissions
            'events.view',
            'events.manage',

            // Pilot System Permissions
            'pilot.access',

            // Achievement System Permissions
            'achievements.view',
            'achievements.manage',
            'achievements.award',

            // // TeamSpeak Permissions
            // 'teamspeak.servergroup.serveradmin',
            // 'teamspeak.idle.extended',
            // 'teamspeak.idle.permanent',
            // 'teamspeak.servergroup.divisionstaff',
            // 'teamspeak.servergroup.webstaff',
            // 'teamspeak.servergroup.rtsm',
            // 'teamspeak.servergroup.leadmentor',
            // 'teamspeak.servergroup.atcstaff',
            // 'teamspeak.servergroup.ptdstaff',
            // 'teamspeak.servergroup.member',
            // 'teamspeak.servergroup.divisioninstructor',
            // 'teamspeak.channel.essex',
            // 'teamspeak.channel.heathrow',
            // 'teamspeak.channel.egtt',
            // 'teamspeak.channel.northern',
            // 'teamspeak.channel.scottish',
            // 'teamspeak.channel.serts',
            // 'teamspeak.channel.swrts',
            // 'teamspeak.channel.military',
            // 'teamspeak.channel.pilot',
            // 'teamspeak.servergroup.globalmoderator',
            // 'teamspeak.servergroup.bogecfounder',
            // 'teamspeak.servergroup.marketingstaff',
            // 'teamspeak.servergroup.communitymanager',
            // 'teamspeak.servergroup.tgncmanager',
            // 'teamspeak.servergroup.atcmentor',
            // 'teamspeak.servergroup.ptdmentor',

            // // Discord Permissions
            // 'discord.member',
            // 'discord.dsg',
            // 'discord.web',
            // 'discord.moderator',
            // 'discord.memberservices',
            // 'discord.marketing',
            // 'discord.trainingmanager',
            // 'discord.atc.divisioninstructor',
            // 'discord.atc.appinstructor',
            // 'discord.atc.twrinstructor',
            // 'discord.atc.ncinstructor',
            // 'discord.atc.examiner',
            // 'discord.atc.mentor.s1',
            // 'discord.atc.mentor.s2',
            // 'discord.atc.mentor.s3',
            // 'discord.atc.mentor.c1',
            // 'discord.atc.mentor.heathrow',
            // 'discord.pilot.examiner',
            // 'discord.pilot.instructor',
            // 'discord.pilot.mentor',
            // 'discord.graphics',
            // 'discord.rostering',
            // 'discord.livestreaming',
            'discord.atc.student.obs',
            'discord.atc.student.heathrow',
            'discord.role-rule.view',
            'discord.role-rule.edit',

            'position-group.view.*',

            'endorsement.temporary.create.*',
            'endorsement.temporary.edit.*',
            'endorsement.bypass.minimumdays',
            'endorsement.bypass.maximumdays',

            'endorsement.create.*',
            'endorsement.create.permanent',
            'endorsement.create.temporary',
            'endorsement.view.*',
            'endorsement.view.solo',

            'endorsement-request.access',
            'endorsement-request.create.*',
            'endorsement-request.view.*',
            'endorsement-request.approve.*',
            'endorsement-request.reject.*',
            'roster.manage',
            'roster.restriction.create',
            'roster.restriction.remove',
            'atc.stats',

            // Discord
            'discord.tag.view',
            'discord.tag.manage',

        ];

        foreach ($permissions as $permission) {
            if (! $permission) {
                continue;
            }
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        try {
            $privacc->givePermissionTo('*');
        } catch (PermissionDoesNotExist $exception) {
            // It doesn't exist...
        }

        // $member->givePermissionTo('discord.member');
    }
}
