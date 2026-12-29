<?php

declare(strict_types=1);

use App\Models\ClientFact;
use App\Models\ClientPageDraft;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Reading\FactModel;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/draft_world.php';

/*
| The page of an agreement is made from the words of the call. What two engines heard differently in it is saved for the project now,
| and that changes nothing on the page: the same lines, with the same question, and no value that nobody has confirmed. The three models
| are stand-ins, and everything in the call is invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    foreach ([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** A call whose line [$at] the second engine heard as [$other]. */
function twoWaysDraft(int $at, string $other): array
{
    $w = draftCall();
    $segments = $w['transcript']->refresh()->segments;
    $segments[$at]['check'] = ['provider' => 'groq', 'label' => 'Groq', 'text' => $other];
    $w['transcript']->update(['segments' => $segments]);

    return $w;
}

it('writes nothing on the page of an agreement that two engines heard differently, until the person says which one is right', function (int $at, string $other, array $without, string $about) {
    $w = twoWaysDraft($at, $other);
    readJobRun();
    $doubt = ClientFact::query()->withoutGlobalScopes()->where(['capture_session_id' => $w['session']->id, 'proof_state' => 'doubt'])->sole();

    // It waits in the project. The page has the other lines with their questions, and neither of the two readings.
    draftWanted($w);
    draftRun();
    expect(draftSeen($w)['state'])->toBe('ready')->and(draftLinesOf(draftSeen($w)))->toBe($without);

    // The person takes the one that the transcript shows: a page that is made then has it as it has every fact. The words of the other
    // engine stand in no transcript, so no page quotes them, whoever finds them right.
    foreach (['first' => true, 'second' => false] as $which => $isThere) {
        ClientPageDraft::query()->withoutGlobalScopes()->where('capture_session_id', $w['session']->id)->delete();
        ClientFact::query()->withoutGlobalScopes()->whereKey($doubt->id)->toBase()->update($doubt->getAttributes()); // as before the tap
        expect(readJobDoor($w)->heardRight($doubt->id, $which))->toBe('stands');
        draftWanted($w);
        draftRun();
        expect(array_any(draftLinesOf(draftSeen($w)), static fn (string $line): bool => str_starts_with($line, $about)))->toBe($isThere, $which);
    }
})->with([
    'a price with a yes' => [0, 'The website is nine thousand riyals.', ['Photos null ask two days are possible'], 'Website'],
    'a day' => [2, 'I will send the photos on Monday the 11th.', ['Website {"money":500000,"unit":"SAR"} ask which money was meant'], 'Photos'],
]);
