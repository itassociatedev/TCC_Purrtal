import test from 'node:test';
import assert from 'node:assert/strict';
import { defaultSettings, loadSettings, changeSetting } from '../resources/js/Pages/Tasks/taskSettings.mjs';
import { assignmentDirectory, eligibleAssignees, taskEditAssignees } from '../resources/js/Pages/Tasks/assignmentDirectory.mjs';
import { canSubmitAssignedTask } from '../resources/js/Pages/Tasks/taskPolicy.mjs';
import { canDelegate, createChildTask } from '../resources/js/Pages/Tasks/collaborativeTasks.mjs';
import { tasksForPreview } from '../resources/js/Pages/Tasks/taskDirectory.mjs';

// Use identified actors so department and branch restrictions are actually exercised.
test('assignments follow the current leadership, department and branch hierarchy', () => {
    const config = defaultSettings(), all = assignmentDirectory(config);
    assert.equal(new Set(all.map(person => person.name)).size, all.length);
    const evpChoices = eligibleAssignees(config, { role: 'EVP' });
    assert.ok(evpChoices.some(person => person.baseRole === 'Operations Manager'));
    assert.ok(evpChoices.some(person => person.baseRole === 'Chief Vet'));
    assert.ok(evpChoices.every(person => ['Operations Manager', 'Chief Vet', 'Team Leader'].includes(person.baseRole) || person.role === 'Corporate Services'));
    const corporate = all.find(person => person.role === 'Corporate Services');
    const corporateChoices = eligibleAssignees(config, {role:corporate.baseRole,roleName:corporate.role,actor:corporate.name});
    assert.ok(corporateChoices.some(person=>person.name===corporate.name));
    assert.ok(!corporateChoices.some(person=>person.baseRole==='EVP'&&person.name!==corporate.name));
    const manager = all.find(person=>person.baseRole==='Operations Manager');
    const managerChoices = eligibleAssignees(config,{role:manager.baseRole,actor:manager.name});
    assert.ok(managerChoices.some(person=>person.baseRole==='Employee'));
    assert.ok(!managerChoices.some(person=>person.baseRole==='EVP'));
    const legacy = structuredClone(config); delete legacy.roleHolders;
    assert.ok(loadSettings(legacy).roleHolders.some(person => person.role === 'Corporate Services'));
});

test('management assignees can submit and coordinate their own work but cannot submit employee work', () => {
    const config = defaultSettings();
    const actor = assignmentDirectory(config).find(person => person.baseRole === 'Team Leader' && person.department === 'Vet Tech');
    const task = { id: 1, template: 'collaborative', assignee: actor.name, department: actor.department, branch: 'Makati', status: 'Not Started', due: '2026-10-30' };
    const context = { role: 'Team Leader', actor: actor.name, department: actor.department };
    assert.equal(canSubmitAssignedTask(task, { role: 'Team Leader', actor }), true);
    assert.equal(canSubmitAssignedTask({ ...task, assignee: 'John Doe' }, { role: 'Team Leader', actor }), false);
    assert.equal(canDelegate(task, context), true);
    const manager = assignmentDirectory(config).find(person => person.baseRole === 'Operations Manager');
    const child = createChildTask(task, [task], config, context, { title: 'Review data', description: 'Lorem ipsum.', assignee: manager.name, branch: manager.branch, due: '2026-10-29' });
    assert.equal(child.assignee, manager.name);
    assert.equal(tasksForPreview([task, child], context).length, 2);
    assert.equal(tasksForPreview([{ ...task, assignee: manager.name, branch: 'Makati' }], { role: 'Operations Manager', branch: 'Alabang', actor: manager.name }).length, 1);
});
test('role members are editable and duplicate identities cannot be added', () => {
    const config = defaultSettings(); const member = config.roleHolders[0];
    const result = changeSetting(config, [], { entity: 'roleHolders', action: 'edit', original: member.name, value: { ...member, name: 'John Doe Role Member' } });
    assert.equal(result.config.roleHolders[0].name, 'John Doe Role Member');
    assert.throws(() => changeSetting(config, [], { entity: 'roleHolders', action: 'add', value: { ...member, name: config.employees[0].name } }), /already/);
    const added = changeSetting(config, [], { entity: 'departments', action: 'add', value: { name: 'Lorem Department' } });
    const all = assignmentDirectory(added.config);
    assert.equal(new Set(all.map(person => person.name)).size, all.length);
});

test('edit choices preserve a TL owner and existing branch without broadening new-task permissions', () => {
    const config = defaultSettings();
    const directory = assignmentDirectory(config);
    const leader = directory.find(person => person.baseRole === 'Team Leader' && person.department === 'Vet Tech');
    const actor = directory.find(person => person.baseRole === 'Team Leader' && person.department === 'IT');
    const scope = { role: 'Team Leader', department: 'IT', actor: actor.name };
    const task = { assignee: leader.name, assigneeRole: leader.role, department: leader.department, branch: 'Makati' };
    const choices = taskEditAssignees(config, scope, task);
    const owner = choices.find(person => person.name === leader.name);
    assert.equal(owner.department, task.department);
    assert.ok(owner.availableBranches.includes(task.branch));
    assert.equal(choices.filter(person => person.name === leader.name).length, 1);
    assert.equal(choices.length, eligibleAssignees(config, scope).length);
    const removed = taskEditAssignees(config, scope, { ...task, assignee: 'John Doe Former Member' });
    assert.equal(removed.find(person => person.name === 'John Doe Former Member').branch, 'Makati');
});

test('a Team Leader can assign their own task when their department has no employee records', () => {
    const config=defaultSettings();
    const leader=config.teamLeaders[0];
    config.employees=config.employees.filter(person=>person.department!==leader.department);
    const choices=eligibleAssignees(config,{role:'Team Leader',department:leader.department,actor:leader.name});
    assert.ok(choices.some(person=>person.name===leader.name));
    assert.ok(choices.find(person=>person.name===leader.name).availableBranches.includes(leader.branch));
});

test('Team Leaders cannot assign Operations Managers or unrelated department employees', () => {
    const config=defaultSettings();
    const leader=config.teamLeaders.find(person=>person.department==='Vet Tech');
    const choices=eligibleAssignees(config,{role:'Team Leader',department:leader.department,actor:leader.name});
    assert.ok(choices.some(person=>person.name===leader.name));
    assert.ok(choices.some(person=>person.baseRole==='Employee'));
    assert.equal(choices.filter(person=>person.baseRole==='Operations Manager').length,0);
    assert.ok(choices.filter(person=>person.baseRole==='Employee').every(person=>person.department===leader.department));
    assert.ok(choices.some(person=>person.baseRole==='Team Leader'&&person.name!==leader.name));
    assert.ok(choices.every(person=>['Employee','Team Leader','Operations Manager'].includes(person.baseRole)||person.role==='Corporate Services'));
});

// A server-authorized review must not disappear in a second client-side scope pass.
test('designated reviewers see their reviews while unrelated employee tasks remain scoped out', () => {
    const scope={role:'EVP',actor:'Executive',actorId:7,directAssigneeNames:['Manager']};
    const tasks=[
        {id:1,assignee:'Employee',_serverReviewerId:7,status:'Pending Review'},
        {id:2,assignee:'Employee',_serverReviewerId:8,status:'Pending Review'},
        {id:3,assignee:'Manager',_serverReviewerId:8,status:'Not Started'},
    ];
    assert.deepEqual(tasksForPreview(tasks,scope).map(task=>task.id),[1,3]);
});
