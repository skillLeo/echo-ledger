<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Pages\Help;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Support\Refusal;
use App\Livewire\Labels\LabelWindows;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\EngineComparison;
use App\Services\Entitlements\Entitlements;
use App\Services\Help\SupportMessages;
use App\Services\InterfaceFlags;
use App\Services\Lists\LabelLists;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Support\Labels\LabelsV2;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * What the server refuses is said in the reader's language on the console (F42 and its follow-up): one place turns a
 * refusal into words (App\Filament\Support\Refusal, ApiError::said()), and every sentence a page can meet has its Urdu.
 * The device API answers in English as before. Read from the code itself, so a new refusal without Urdu fails here.
 */

/** The services whose refusals the console's pages show; the rest answer the apps alone. */
const REFUSING_SERVICES = [
    'Accounts/AccountProof', 'Accounts/Avatars', 'Accounts/Invitations', 'Accounts/InviteLinks', 'Accuracy/AccuracyLab',
    'Assist/AssistAsk', 'CallRules', 'ChunkedUploadService', 'ClientAi/ClientWorkspace', 'ConsoleUploads', 'EngineComparison', 'Entitlements/Entitlements',
    'Feedback/AppFeedbacks', 'Help/SupportMessages', 'Library/SavedViews', 'LibraryOrganiser', 'Lists/LabelLists',
    'PairingService', 'Projects/FilingRules', 'Projects/ProjectTree', 'RetentionPolicy', 'Retranscriber', 'SessionLifecycle', 'ShareLinks',
    'Sharing/RequestSubmissionChanges', 'Sharing/Teammates', 'Storage/AudioBin', 'Storage/StorageAccount', 'TranscribeLater', 'TranscriptEditor',
    'TranscriptImprover', 'Usage/AiOff', 'Usage/AskOnce', 'Views/TranscriptViews', 'Workspaces/PlanLimits',
    'Workspaces/WorkspaceEraser', 'Workspaces/Workspaces',
];

/** The shape of a request that no page can send. */
const NEVER_ON_A_PAGE = [
    'The search is text.', 'The :field must be one of :allowed.', 'That is not one of the preferences.',
];

/** The services whose plain RuntimeException a page says; in the others it is a fault of the server (the error page). */
const SAID_AS_RUNTIME = ['Accuracy/AccuracyLab', 'EngineComparison', 'Retranscriber', 'TranscriptImprover', 'Views/TranscriptViews'];

/** @return array<string, string> */
function urduLines(): array
{
    return json_decode((string) file_get_contents(lang_path('ur.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<Node> the parts a sentence is chosen from: both sides of a choice, every arm of a match */
function choices(Node\Expr $e): array
{
    return match (true) {
        $e instanceof Node\Expr\Ternary => [...choices($e->if ?? $e->cond), ...choices($e->else)],
        $e instanceof Node\Expr\BinaryOp\Coalesce => [...choices($e->left), ...choices($e->right)],
        $e instanceof Node\Expr\Match_ => array_merge(...array_map(fn (Node\MatchArm $arm): array => choices($arm->body), $e->arms)),
        // Translated already where it is thrown: its key is the sentence.
        $e instanceof Node\Expr\FuncCall && $e->name instanceof Node\Name && $e->name->toString() === '__' => choices($e->args[0]->value),
        default => [$e],
    };
}

/**
 * Every sentence [$service] refuses with, and the places where one is put together from parts (so no Urdu can be found).
 *
 * @return array{sentences: list<string>, joined: list<string>}
 */
function refusalsOf(string $service): array
{
    $path = app_path("Services/{$service}.php");
    $code = (string) file_get_contents($path);
    $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
    $class = 'App\\Services\\'.str_replace('/', '\\', $service);
    $finder = new NodeFinder;
    $given = [];
    foreach ($finder->findInstanceOf($tree, Node\Expr\New_::class) as $new) {
        $name = $new->class instanceof Node\Name ? $new->class->getLast() : '';
        $at = ['ApiError' => 2, 'RetranscribeRefused' => 1, 'RuntimeException' => in_array($service, SAID_AS_RUNTIME, true) ? 0 : null, 'InvalidArgumentException' => 0,
            'ConflictHttpException' => 0, 'HttpException' => 1][$name] ?? null;
        if ($at !== null && isset($new->args[$at])) {
            $given[] = $new->args[$at]->value;
        }
    }
    // A service's own helper, fail('name', 'Sentence.') and the like: the sentence is its last text.
    foreach ($finder->find($tree, fn (Node $n): bool => ($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall)
        && $n->name instanceof Node\Identifier && in_array($n->name->toString(), ['fail', 'invalid', 'refusedFile'], true)) as $call) {
        /** @var Node\Expr\StaticCall|Node\Expr\MethodCall $call */
        if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toString() === 'FieldErrors') {
            // [field => [[code, sentence], …]]
            foreach ($finder->find($call->args, fn (Node $n): bool => $n instanceof Node\Expr\Array_ && count($n->items) >= 2 && $n->items[0]->key === null
                && $n->items[0]->value instanceof Node\Scalar\String_ && $n->items[1]->value instanceof Node\Scalar\String_) as $problem) {
                $given[] = $problem->items[1]->value;
            }

            continue;
        }
        $texts = array_values(array_filter($call->args, fn (Node\Arg $arg): bool => ! $arg->value instanceof Node\Expr\Array_));
        $given[] = $texts[array_key_last($texts)]->value;
    }
    $sentences = $joined = [];
    foreach ($given as $expression) {
        foreach (choices($expression) as $part) {
            if ($part instanceof Node\Scalar\String_) {
                $sentences[] = $part->value;
            } elseif ($part instanceof Node\Expr\ClassConstFetch && $part->class instanceof Node\Name && $part->name instanceof Node\Identifier && $part->class->toString() === 'self') {
                $sentences[] = (new ReflectionClassConstant($class, $part->name->toString()))->getValue();
            } elseif ($part instanceof Node\Scalar\InterpolatedString || $part instanceof Node\Expr\BinaryOp\Concat) {
                $joined[] = "{$service}:{$part->getStartLine()}";
            }
        }
    }
    // The sentences it holds as constants and refuses with later (a name that is taken, a full account).
    foreach ((new ReflectionClass($class))->getReflectionConstants() as $constant) {
        if ($constant->getDeclaringClass()->getName() === $class && is_string($constant->getValue()) && preg_match('/^\p{Lu}.*\s.*\p{Ll}/u', $constant->getValue()) === 1
            && preg_match('/\bself::'.$constant->getName().'\b/', $code) === 1 && preg_match('/(MESSAGE|TAKEN|CLOSED|USED_UP|TOO_|NOT_|UNREADABLE|IN_PROGRESS)/', $constant->getName()) === 1) {
            $sentences[] = $constant->getValue();
        }
    }

    return ['sentences' => array_values(array_unique($sentences)), 'joined' => $joined];
}

it('has Urdu for every sentence a service refuses with on the console', function (string $service) {
    $refusals = refusalsOf($service);
    $missing = array_values(array_diff(array_filter($refusals['sentences'], fn (string $s): bool => ! isset(urduLines()[$s])), NEVER_ON_A_PAGE));

    expect($missing)->toBe([])
        // A name or an amount is given apart (ApiError's values): put into the sentence, its Urdu is never found.
        ->and($refusals['joined'])->toBe([]);
})->with(REFUSING_SERVICES);

it('says of an engine that may not hear customers why it cannot be the first one, in both languages and without its name', function () {
    $run = CaptureSession::factory()->create()->transcripts()->create(['kind' => TranscriptKind::Trial, 'provider' => SttProviderKey::ElevenLabs->value, 'status' => TranscriptStatus::Completed, 'language' => 'ar']);
    $english = 'This engine may not hear customers now, so it cannot be the first engine of a language.';

    expect(fn () => app(EngineComparison::class)->pick($run))->toThrow(RuntimeException::class, $english);
    app()->setLocale('ur');
    expect(Refusal::words(new RuntimeException($english)))->toMatch('/\p{Arabic}/u')->not->toContain('engine');
});

it('has Urdu for what a locked feature says, whatever the feature', function () {
    foreach ([...array_keys(Entitlements::LOCKED), 'something_new'] as $feature) {
        $english = Entitlements::lockedMessage($feature);
        app()->setLocale('en');
        expect(Entitlements::locked($feature)->said())->toBe($english)->and(Entitlements::locked($feature)->getMessage())->toBe($english);
        app()->setLocale('ur');
        expect(Entitlements::locked($feature)->said())->not->toBe($english)->toMatch('/\p{Arabic}/u')->not->toContain(':brand')
            ->and(Entitlements::locked($feature)->getMessage())->toBe($english);
    }
});

it('keeps the number of a device limit in both languages', function (int $limit) {
    $english = PlanLimits::devicesMessage($limit);

    expect($english)->toContain((string) $limit)->not->toContain(':count')
        ->and(urduLines())->toHaveKey(str_replace(" {$limit} devices", ' :count devices', $english));
})->with([1, 2, 5]);

it('says a refusal in the language of the page, whatever kind it is', function () {
    $named = new ApiError(409, 'list_exists', 'You already have a list called :name.', values: ['name' => 'Site :max visits']);
    expect(Refusal::words($named))->toBe('You already have a list called Site :max visits.');

    app()->setLocale('ur');
    expect(Refusal::words($named))->toMatch('/\p{Arabic}/u')->toContain('Site :max visits')->not->toContain('already')
        ->and(Refusal::words(new RuntimeException('Only a finished run can become the transcript.')))->toBe(urduLines()['Only a finished run can become the transcript.'])
        // No Urdu yet: the English is said, never nothing.
        ->and(Refusal::words(new RuntimeException('A sentence nobody has written yet.')))->toBe('A sentence nobody has written yet.');
});

it('leaves no page of the console that shows a refusal as the server wrote it', function () {
    $own = [];
    foreach ([app_path('Filament'), app_path('Livewire'), resource_path('views/filament'), resource_path('views/livewire')] as $folder) {
        foreach (is_dir($folder) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            // The team's own pages are in English.
            if (str_ends_with($file->getPathname(), '.php') && ! preg_match('~/admin/~i', $file->getPathname()) && $file->getFilename() !== 'Refusal.php'
                && str_contains((string) file_get_contents($file->getPathname()), 'getMessage()')) {
                $own[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($own)->toBe([]);
});

/** The person of these pages, on the redesigned console in [$language]. */
function readerOf(string $language): User
{
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $person = Fx::user(['name' => 'Bilal Qureshi']);
    $person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    test()->actingAs($person, 'web');
    app()->setLocale($language);

    return $person;
}

it('says on the page why a label, a message to support or a device is refused, in the page\'s language', function (string $language, string $label, string $support, string $device) {
    $person = readerOf($language);
    app(LabelLists::class)->create((int) $person->current_workspace_id, $person->id, 'Site visits', null);
    Livewire::test(Sidebar::class)->callAction('newLabel', ['name' => 'Site visits'])->assertNotified($label);

    $this->freezeTime();
    app(SettingsRepository::class)->set('support.email', 'support@example.test');
    foreach (range(1, SupportMessages::PER_HOUR) as $_) {
        RateLimiter::hit('support:u'.$person->id, 3600);
    }
    Livewire::test(Help::class)->callAction('contactSupport', ['subject' => 'Hello', 'message' => 'A question.'])->assertNotified($support);

    Plan::personal()->update(['max_devices' => 1]);
    Fx::device($person);
    WebProof::remember();
    $error = Livewire::test(ListDevices::class)->mountAction('pair')->get('mountedActions.0.data.pairing.error');
    expect($error)->toBe($device);
})->with([
    'Urdu' => ['ur', "آپ کے پاس \u{2068}Site visits\u{2069} نام کی فہرست پہلے سے ہے۔",
        "ابھی بہت زیادہ پیغامات ہو گئے۔ \u{2068}60\u{2069} منٹ بعد دوبارہ کوشش کریں، یا \u{2068}support@example.test\u{2069} پر لکھیں۔",
        'آپ کے پلان میں 1 ڈیوائس سائن اِن ہو سکتی ہے۔ دوسری کو سائن آؤٹ کریں (اکاؤنٹ ← ڈیوائسز)، یا اپ گریڈ کریں۔'],
    'English' => ['en', 'You already have a list called Site visits.', 'Too many messages for now. Try again in 60 minutes, or write to support@example.test.',
        'Your plan signs in 1 device. Sign out the other one (Account → Devices), or upgrade.'],
]);

it('says in the label editor what only the server refuses, in the page\'s language', function (string $language, string $icon) {
    readerOf($language);
    app(InterfaceFlags::class)->set(LabelsV2::FLAG, true, 0, [], [], 'everyone');
    Livewire::test(LabelWindows::class)->call('openNew')->set('name', 'Site visits')->set('icon', 'no-such-icon')->call('save')->assertSet('refused', $icon);
})->with([
    'Urdu' => ['ur', 'فہرست میں سے کوئی آئیکن چنیں۔'],
    'English' => ['en', 'Choose an icon from the list.'],
]);

it('says why a file is not taken in the language of the page that uploads it', function (string $language, string $type, string $empty) {
    readerOf($language);
    // As a real request to it starts: outside the console's panel, in English. The route finds the reader's language.
    Filament::setCurrentPanel(null);
    app()->setLocale('en');
    $file = ['name' => 'notes.txt', 'size' => 20, 'sha256' => str_repeat('a', 64), 'type' => 'text/plain'];
    $refused = $this->postJson(route('admin.uploads.store'), $file)->assertStatus(422)->assertJsonPath('code', 'unsupported_type')->json('message');
    expect(str_replace(["\u{2068}", "\u{2069}"], '', $refused))->toBe($type);

    $this->postJson(route('admin.uploads.store'), ['size' => 0] + $file)->assertStatus(422)->assertJsonPath('errors.size.0', $empty);
})->with([
    'Urdu' => ['ur', 'یہ آواز یا ویڈیو کی ایسی فائل نہیں جو EchoLedger پڑھ سکے۔', 'یہ فائل خالی ہے۔'],
    'English' => ['en', 'This is not a sound or video file EchoLedger can read.', 'This file is empty.'],
]);
