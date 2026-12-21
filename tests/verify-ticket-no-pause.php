<?php
// Optional local integration check: all writes are rolled back and notifications faked.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{Ticket, User};
use App\Services\{TicketAccess, TicketSla};
use Illuminate\Support\Facades\{DB, Notification, Route};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
Notification::fake(); DB::beginTransaction();
try {
    $users = User::with('position')->get(); $sla = app(TicketSla::class);
    $source = Ticket::where('is_preview', false)->firstOrFail();
    $ticket = $source->replicate(); $ticket->status = 'in_progress'; $ticket->save();
    $check = function ($ok, $message) { if (!$ok) throw new RuntimeException($message); echo 'PASS: '.$message.PHP_EOL; };
    foreach (['leader', 'member', 'employee'] as $role) {
        $actor = $users->first(fn ($user) => TicketAccess::role($user) === $role);
        if (!$actor) throw new RuntimeException('Position fixture missing');
        $ticket->assigned_to = $actor->id; $ticket->save(); $sla->enroll($ticket, $actor, now());
        $state = $ticket->sla_state; $count = $ticket->activities()->count();
        foreach (['pause', 'resume'] as $action) {
            try { $sla->apply($ticket, $actor, $role, ['action' => $action, 'note' => 'Must fail']); throw new RuntimeException('Service allowed retired timer action'); }
            catch (ValidationException $error) { $check(isset($error->errors()['action']) && $ticket->fresh()->sla_state === $state && $ticket->activities()->count() === $count, $role.' service '.$action.' denied without state/history changes'); }
            $request = Request::create('/tickets/'.$ticket->id, 'PATCH', ['action' => $action, 'note' => 'Must fail']);
            $request->setUserResolver(fn () => $actor); $request->setLaravelSession($app['session']->driver());
            $request->setRouteResolver(fn () => Route::getRoutes()->getByName('tickets.update'));
            try { app(App\Http\Controllers\TicketController::class)->update($request, $ticket); throw new RuntimeException('Controller allowed retired timer action'); }
            catch (ValidationException $error) { $check(isset($error->errors()['action']), $role.' HTTP '.$action.' rejected'); }
            catch (HttpException $error) { $check($error->getStatusCode() === 403, $role.' cannot manage timer'); }
        }
    }
    Notification::assertNothingSent();
} finally { DB::rollBack(); }
