# Users: who did what, with as little personal data as possible

## What the agent does on its own

- Every HTTP line gets `user_id`: the user of `$request->user()`, read after the route's middleware ran, so a route behind `auth:admin` gets the admin guard's user. Jobs keep the `user_id` of the trace that queued them; commands get it when a user is logged in.
- When the user model implements `Skeylup\OwlogsAgent\Contracts\HasLogContext`, every line also gets `extra.user` (what `toLogContext()` returns) and `extra.user_label` (shown in the Owlogs UI). Without it, Owlogs knows the id only.
- A user resolved later than the middleware (Sanctum, GraphQL) is looked up with `auth()->user()` when the line is written.

## 1. `HasLogContext` on the user model

When the model implements it already, review what it returns: personal data (email, phone), secrets, nested models. Propose to remove what the traces do not need. When it is missing, propose it. Keys must be stable (the same for every user), scalar, and useful to understand a trace: id, role, plan, tenant, account state. Ask the user before adding anything personal.

```php
use Skeylup\OwlogsAgent\Contracts\HasLogContext;

class User extends Authenticatable implements HasLogContext
{
    public function toLogContext(): array
    {
        return [
            'id' => $this->getKey(),
            'role' => $this->role,
            'plan' => $this->plan,
            'team_id' => $this->current_team_id,
        ];
    }

    public function getLogContextLabel(): string
    {
        return $this->name ?: "User #{$this->getKey()}";
    }
}
```

Ask about the label: a name or an email makes traces readable but is personal data in every line; `User #42` is enough when the team looks users up in its own admin. Never a secret, a hashed password, a 2FA secret, a token, a phone number or an address in `toLogContext()`. Flatten relations to scalars (`team_id`, `team_name`): a nested model is sent as it is.

Use the same interface on the main domain models of the chosen workflows (order, invoice, subscription, project) so `['order' => $order]` in a log gives the useful fields instead of a bare id. The `owlogs-agent` skill's `references/has-log-context.md` has the full rules.

## 2. Several guards

Read `config/auth.php`. For each guard other than the default one, check how its routes authenticate:

- Behind `auth:<guard>` middleware: covered.
- Authenticated by hand (`Auth::guard('partner')->user()` in a controller, a custom middleware that does not call `shouldUse()`): the lines carry no user. Propose `Auth::shouldUse('<guard>')` in that middleware, or the user in the context of the workflow's decision logs.
- API tokens: Sanctum and Passport users are resolved when the line is written.

## 3. Impersonation

Detect it: `lab404/laravel-impersonate`, `stechstudio/filament-impersonate`, or a custom session key (`impersonate`, `impersonator_id`). While impersonating, `auth()->user()` is the impersonated user: every line is attributed to them, and the admin disappears from the trace.

Propose:

1. Two boundary lines, at the start and the end:
   ```php
   Log::info('impersonation.started', ['impersonator' => $admin, 'impersonated' => $target]);
   Log::info('impersonation.ended', ['impersonator' => $admin, 'impersonated' => $target]);
   ```
2. The impersonator on every line of the session, in a middleware that runs on each request:
   ```php
   if ($impersonatorId = session('impersonator_id')) {
       \Illuminate\Support\Facades\Context::add('impersonator_id', $impersonatorId);
   }
   ```
   (Laravel 11 and later; use the package's own way to read the impersonator.)

## 4. Tenants

If the app has tenants (`stancl/tenancy`, `spatie/laravel-multitenancy`, a `team_id` or `tenant_id` on most tables), the same id can mean different rows in different tenants. Put the tenant key in `toLogContext()` of the user and of tenant-scoped models, and in the context of tenant-scoped decision logs. Leave it out for actions outside any tenant (sign-up, global billing).

## 5. Emails in the automatic lines

Tell the user: `auth.login`, `auth.failed`, `auth.logout`, `auth.password_reset` and `auth.email_verified` put the email in their message, and `mail.sent` puts the recipients. Redaction masks context keys, not messages. If that is not acceptable, the only switch is to turn the toggle off (`OWLOGS_AUTO_AUTH_*`, `OWLOGS_AUTO_MAIL_SENT`); propose it, do not decide it.
