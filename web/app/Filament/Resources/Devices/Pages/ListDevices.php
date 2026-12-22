<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devices\Pages;

use App\Exceptions\ApiError;
use App\Filament\Concerns\DismissesSetupChecklist;
use App\Filament\Concerns\WatchesPairing;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\NavFrame;
use App\Models\Device;
use App\Models\User;
use App\Services\PairingService;
use App\Support\Brand;
use chillerlan\QRCode\QRCode;
use Filament\Actions\Action;
use Filament\Forms\Components\ViewField;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

class ListDevices extends ListRecords
{
    use DismissesSetupChecklist;
    use WatchesPairing;

    protected static string $resource = DeviceResource::class;

    /**
     * Since v2.0 (W-207): in the new frame the title is in the console's language; classic keeps its English. With the
     * three levels it is Setup & health's Devices tab (DES-07), titled by its group as Settings › Devices is.
     */
    public function getTitle(): string|Htmlable
    {
        return match (true) {
            ConsoleV2::frame() => NavFrame::setupTitle(),
            ConsoleV2::shell() => __('Devices'),
            default => parent::getTitle(),
        };
    }

    protected function getHeaderActions(): array
    {
        // Since v2.0 (W-207): in the new frame Sign in a device and its window are in the console's language; classic
        // keeps its English words.
        $v2 = ConsoleV2::shell();
        $t = fn (string $words): string => $v2 ? __($words) : $words;

        return [
            Action::make('pair')
                ->label($t('Sign in a device'))
                ->icon(Heroicon::OutlinedQrCode)
                ->modalHeading($t('Sign in a phone or computer'))
                ->modalDescription(fn (): string => match (true) {
                    ! ConfirmItsYou::done() => ConfirmItsYou::line(),
                    $v2 => __('Scan the QR code in the :app app, or type the code. It works once and expires in 10 minutes.', ['app' => Brand::name()]),
                    default => 'Scan the QR code in the '.Brand::name().' app, or type the code. It works once and expires in 10 minutes.',
                })
                // The app keeps a lasting token: "Confirm it's you" first (ConfirmItsYou), then the code.
                ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
                // fillForm runs once on mount, so the code is generated exactly once per modal.
                ->fillForm(fn (): array => ConfirmItsYou::done() ? $this->newPairingForm() : [])
                // The new frame's copy of the window's body has its words in the console's language (W-207).
                ->schema(self::pairingSchema())
                ->modalSubmitAction(fn (Action $action) => ConfirmItsYou::done() ? false : $action->label(__('Continue')))
                ->modalCancelActionLabel(fn (): string => ConfirmItsYou::done() ? $t('Done') : __('Cancel'))
                ->modalWidth('md')
                // After the proof the same window shows the code: filled in, and kept open.
                ->action(function (array $data, Schema $schema, Action $action): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $schema->fill($this->newPairingForm());
                    $action->halt();
                }),
        ];
    }

    /** @return array{pairing: array<string, string>} A new code for any new device, with its QR. */
    private function newPairingForm(): array
    {
        $pairing = app(PairingService::class);
        /** @var User $user */
        $user = auth()->user();
        try {
            $code = $pairing->createCode($user);
        } catch (ApiError $e) {
            return ['pairing' => ['error' => $e->getMessage()]]; // plan device limit (B20)
        }
        $this->watchPairing($code);

        return ['pairing' => ['code' => $code, 'qr' => (new QRCode)->render($pairing->qrPayload($code)), 'url' => rtrim((string) config('app.url'), '/')]];
    }

    /**
     * A pairing window's body: the proof until it is given, then the QR and code (the row's Sign in again too).
     *
     * @return list<Component>
     */
    public static function pairingSchema(): array
    {
        return [
            ConfirmItsYou::field(),
            ViewField::make('pairing')->view(ConsoleV2::shell() ? 'filament.v2.pair-device' : 'filament.pair-device')->hiddenLabel()
                ->visible(fn (): bool => ConfirmItsYou::done()),
        ];
    }

    /**
     * "Sign in again" (since v1.6): a code bound to one of the person's own devices that is signed out, revoked or
     * expired; the app comes back on the same row. Nothing before "Confirm it's you" (ConfirmItsYou).
     *
     * @return array{pairing?: array<string, string>}
     */
    public function signInAgainForm(Device $record): array
    {
        if (! ConfirmItsYou::done()) {
            return [];
        }
        /** @var User $user */
        $user = auth()->user();
        try {
            $code = app(PairingService::class)->createBoundCode($user, (string) $record->getKey());
        } catch (ApiError|ValidationException $e) {
            return ['pairing' => ['error' => $e->getMessage()]];
        }
        $this->watchPairing($code);

        return ['pairing' => ['code' => $code, 'qr' => (new QRCode)->render(app(PairingService::class)->qrPayload($code)), 'url' => rtrim((string) config('app.url'), '/')]];
    }

    /** A list page is the top of its section: no "Sessions > List" trail (C3). */
    public function getBreadcrumbs(): array
    {
        return [];
    }
}
