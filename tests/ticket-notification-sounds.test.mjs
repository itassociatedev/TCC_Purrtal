import test from 'node:test';
import assert from 'node:assert/strict';
import {ticketSoundAction,freshTicketSoundEvents} from '../resources/js/Components/ticketNotificationSounds.mjs';
test('ticket event prefixes select matching shared sounds without matching subject text',()=>{
 const cases=[['New ticket #MKT-HW-2600001: overdue computer','New task'],['New imported ticket #ALB-SW-2600001: issue','New task'],['Ticket #MKT-HW-2600001 has been assigned to you.','Ping'],['Ticket #MKT-HW-2600001 was returned for revision: fix details','Revision requested'],['Ticket #MKT-HW-2600001 was rejected: reason','Task denied'],['Ticket #MKT-HW-2600001 was revised and resubmitted.','Submitted for review'],['Ticket #MKT-HW-2600001: Resolution SLA target breached.','Task overdue'],['Ticket #MKT-HW-2600001: Only 20% or less of the resolution allowance remains.','Follow-up'],['Ticket #MKT-HW-2600001: Requester reply: overdue approved denied','Follow-up'],['Ticket #MKT-HW-2600001: Resolved. Please verify service','Task approved'],['Ticket #MKT-HW-2600001: Closed: done','Task approved'],['Ticket #MKT-HW-2600001: Priority escalation: Critical','Ping']];
 cases.forEach(([message,expected])=>assert.equal(ticketSoundAction(message),expected));
});
test('repeated feed refreshes and read mutations do not replay alerts',()=>{
 const seen=new Set(['old']);
 const notices=[{id:'old',data:{message:'New ticket #1: old'}},{id:'new',data:{message:'New ticket #2: new'}},{id:'read',read_at:'now',data:{message:'New ticket #3: read'}}];
 assert.deepEqual(freshTicketSoundEvents(notices,seen),[{action:'New task'}]);
 assert.deepEqual(freshTicketSoundEvents(notices,seen),[]);
 assert.deepEqual(freshTicketSoundEvents([{...notices[1],read_at:'now'}],seen),[]);
});
