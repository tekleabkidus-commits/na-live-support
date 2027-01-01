<script setup lang="ts">
// B5-J04, J06: teams cross departments. Every member shows the role and the departments it reaches; whoever a queue
// of the team would pass over is named, with the department that is missing and the two ways to put it right.
import { inject, ref } from 'vue';
import AddPerson from './AddPerson.vue';
import { initials, ORG, type Team, type TeamMember } from './types';

const org = inject(ORG)!;
const { t, tr } = org;
const editing = ref<string | null>(null);
const name = ref('');
const sure = ref(false);
const adding = ref<string | null>(null);

function chips(member: TeamMember): string[] {
    const role = member.role ?? t.teams.no_role;
    if (member.everywhere) return [tr(t.teams.role_all, { role })];
    if (member.chips.length === 0) return [role];
    return member.chips.map((chip) => `${role} · ${chip.department}`);
}
function summary(team: Team): string {
    const words = team.members.length === 1 ? t.teams.members_one : t.teams.members;
    return team.served_departments.length === 0
        ? team.members.length === 1
            ? t.teams.members_only_one
            : tr(t.teams.members_only, { count: team.members.length })
        : tr(words, {
              count: team.members.length,
              departments: team.served_departments.map((d) => d.name).join(' · '),
          });
}
function edit(team: Team): void {
    editing.value = editing.value === team.id ? null : team.id;
    name.value = team.name;
    sure.value = false;
}
async function rename(team: Team): Promise<void> {
    if (await org.saveTeam(team, name.value)) editing.value = null;
}
</script>

<template>
    <section data-testid="org-teams" class="og-stack">
        <p v-if="org.teams.value.length === 0" class="og-empty" data-testid="org-no-teams">
            {{ t.teams.empty }}
        </p>
        <div
            v-for="team in org.teams.value"
            :key="team.id"
            class="og-card"
            :data-team-row="team.name"
        >
            <div class="og-row">
                <b class="og-title">{{ team.name }}</b>
                <span class="og-count start">{{ summary(team) }}</span>
                <button
                    v-if="org.can['org.teams.manage']"
                    type="button"
                    class="og-btn sm end"
                    :aria-expanded="editing === team.id"
                    :aria-label="tr(t.teams.edit, { name: team.name })"
                    data-testid="team-edit"
                    @click="edit(team)"
                >
                    {{ t.edit }}
                </button>
            </div>
            <form v-if="editing === team.id" class="og-inline" @submit.prevent="void rename(team)">
                <label class="og-field">
                    <span>{{ t.teams.name }}</span>
                    <input
                        v-model="name"
                        class="og-in"
                        required
                        maxlength="120"
                        data-testid="team-name"
                    />
                </label>
                <button
                    type="submit"
                    class="og-btn p"
                    :disabled="org.busy.value || name.trim() === '' || name === team.name"
                >
                    {{ t.save }}
                </button>
                <button v-if="!sure" type="button" class="og-btn danger" @click="sure = true">
                    {{ t.teams.delete }}
                </button>
                <span v-else class="og-sure" role="alert">
                    {{ tr(t.teams.delete_sure, { name: team.name }) }}
                    <button
                        type="button"
                        class="og-btn danger"
                        :disabled="org.busy.value"
                        data-testid="team-delete"
                        @click="void org.deleteTeam(team)"
                    >
                        {{ t.teams.delete }}
                    </button>
                    <button type="button" class="og-btn" @click="sure = false">
                        {{ t.wizard.cancel }}
                    </button>
                </span>
                <p v-if="org.failed.value?.at === 'team:' + team.id" role="alert" class="og-error">
                    {{ org.failed.value.text }}
                </p>
            </form>
            <p v-if="team.members.length === 0" class="og-row soft">{{ t.teams.nobody }}</p>
            <div v-for="member in team.members" :key="member.user_id" class="og-row">
                <span aria-hidden="true" class="og-face">{{ initials(member.name) }}</span>
                <span class="og-title">{{ member.name }}</span>
                <span class="og-badges">
                    <span v-if="member.is_lead" class="og-chip">{{ t.teams.lead }}</span>
                    <span v-for="chip in chips(member)" :key="chip" class="og-chip">{{
                        chip
                    }}</span>
                </span>
                <span v-if="member.also_in.length" class="og-count start">{{
                    tr(t.teams.also_in, { teams: member.also_in.join(', ') })
                }}</span>
                <button
                    v-if="org.can['org.teams.manage'] && member.warnings.length === 0"
                    type="button"
                    class="og-btn sm end"
                    :disabled="org.busy.value"
                    :aria-label="tr(t.teams.remove_named, { name: member.name, team: team.name })"
                    data-testid="team-member-out"
                    @click="void org.removeTeamMember(team.id, member.user_id)"
                >
                    {{ t.remove }}
                </button>
            </div>
            <template v-for="member in team.members" :key="'w-' + member.user_id">
                <div
                    v-for="warning in member.warnings"
                    :key="warning.department_id"
                    class="og-warnbox flat"
                    data-testid="team-config-warning"
                >
                    <p>
                        <span aria-hidden="true">▲ </span>
                        <b>{{
                            tr(t.teams.warning, {
                                name: member.name,
                                department: warning.department,
                            })
                        }}</b>
                        {{
                            tr(t.teams.warning_body, {
                                department: warning.department,
                                team: team.name,
                            })
                        }}
                    </p>
                    <div class="og-acts">
                        <button
                            v-if="org.can['org.departments.manage']"
                            type="button"
                            class="og-btn p"
                            :disabled="org.busy.value"
                            :data-give-access="member.user_id"
                            @click="
                                void org.addPerson(
                                    'department',
                                    warning.department_id,
                                    member.user_id,
                                )
                            "
                        >
                            {{ tr(t.teams.give_access, { department: warning.department }) }}
                        </button>
                        <button
                            v-if="org.can['org.teams.manage']"
                            type="button"
                            class="og-btn warn"
                            data-testid="team-remove-member"
                            @click="void org.removeTeamMember(team.id, member.user_id)"
                        >
                            {{ t.teams.remove }}
                        </button>
                    </div>
                </div>
            </template>
            <p
                v-if="org.failed.value?.at === 'out:' + team.id"
                role="alert"
                class="og-error og-pad"
            >
                {{ t.teams.remove_failed }}
            </p>
            <div v-if="org.can['org.teams.manage']" class="og-pad">
                <button
                    v-if="adding !== team.id"
                    type="button"
                    class="og-btn dashed"
                    data-testid="team-add"
                    @click="adding = team.id"
                >
                    + {{ tr(t.add.to_team, { name: team.name }) }}
                </button>
                <AddPerson
                    v-else
                    :label="tr(t.add.to_team, { name: team.name })"
                    :placeholder="t.add.choose"
                    :button="t.add.button"
                    :everyone="t.add.everyone"
                    :staff="org.staff.value"
                    :taken="team.members.map((m) => m.user_id)"
                    :busy="org.busy.value"
                    testid="team-add-person"
                    @add="void org.addPerson('team', team.id, $event)"
                />
                <p v-if="org.failed.value?.at === 'add:' + team.id" role="alert" class="og-error">
                    {{ t.add.failed }}
                </p>
            </div>
        </div>
    </section>
</template>
