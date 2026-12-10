<?php

use App\Actions\Maintenance\ScheduleMaintenance;
use App\Enums\BookingStatus;
use App\Enums\DepartureStatus;
use App\Enums\MaintenanceType;
use App\Filament\Resources\Bookings\Pages\CreateBooking;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Filament\Resources\Departures\Pages\CreateDeparture;
use App\Filament\Resources\Departures\Pages\ViewDeparture;
use App\Filament\Resources\MaintenanceOrders\Pages\CreateMaintenanceOrder;
use App\Filament\Widgets\FleetTimeline;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Departure;
use App\Models\MaintenanceOrder;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(); // roles + datos de ejemplo
    $this->actingAs(User::where('email', 'admin@tortugas.test')->first());
});

it('abre todas las pantallas del panel', function () {
    $boat = Asset::where('name', 'Carey I')->first();
    $van = Asset::where('name', 'Van 1')->first();
    $departure = Departure::first();
    $booking = Booking::first();
    $order = MaintenanceOrder::first();
    $service = Service::first();

    $urls = [
        '/admin',
        '/admin/embarcaciones', "/admin/embarcaciones/{$boat->id}", "/admin/embarcaciones/{$boat->id}/edit", '/admin/embarcaciones/create',
        '/admin/vehiculos', "/admin/vehiculos/{$van->id}",
        '/admin/salidas', "/admin/salidas/{$departure->id}", '/admin/salidas/create',
        '/admin/reservas', "/admin/reservas/{$booking->id}", "/admin/reservas/{$booking->id}/edit", '/admin/reservas/create',
        "/admin/reservas/create?departure={$departure->id}",
        '/admin/mantenimiento', "/admin/mantenimiento/{$order->id}", "/admin/mantenimiento/{$order->id}/edit", '/admin/mantenimiento/create',
        '/admin/servicios', "/admin/servicios/{$service->id}", "/admin/servicios/{$service->id}/edit", '/admin/servicios/create',
        '/admin/clientes', '/admin/personal', '/admin/ubicaciones',
    ];

    foreach ($urls as $url) {
        $this->get($url)->assertOk();
    }
});

it('agrupa las unidades del mantenimiento por tipo', function () {
    $options = Livewire::test(CreateMaintenanceOrder::class)
        ->instance()->form->getComponent('asset_id')->getOptions();

    expect($options)->each->toBeArray()
        ->and(collect($options)->flatten()->all())->toContain('Carey I', 'Van 1');
});

it('una embarcación no aparece entre los vehículos', function () {
    $this->get('/admin/vehiculos/'.Asset::where('name', 'Carey I')->value('id'))->assertNotFound();
});

it('crea una reserva desde el asistente con los horarios disponibles', function () {
    $departure = Departure::whereHas('service', fn ($q) => $q->where('slug', 'catamaran-snorkel-to-el-cielo'))->orderBy('starts_at')->first();

    Livewire::test(CreateBooking::class)
        ->fillForm([
            'service_id' => $departure->service_id,
            'date' => $departure->starts_at->tz('America/Cancun')->toDateString(),
            'adults' => 2,
            'children' => 1,
            'slot' => 'd:'.$departure->id,
            'customer_name' => 'Sarah Miller',
            'customer_email' => 'sarah@example.com',
            'channel' => 'whatsapp',
            'cruise_ship' => 'Wonder of the Seas',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Booking::where('cruise_ship', 'Wonder of the Seas')->first())
        ->pax->toBe(3)
        ->departure_id->toBe($departure->id);
});

it('sugiere un cliente existente y lo reutiliza en la reserva', function () {
    $customer = Customer::create(['name' => 'Laura Gómez', 'email' => 'laura@example.com', 'phone' => '9871112233']);
    $departure = Departure::whereHas('service', fn ($q) => $q->where('slug', 'catamaran-snorkel-to-el-cielo'))->orderBy('starts_at')->first();
    $before = Customer::count();

    $page = Livewire::test(CreateBooking::class);

    expect($page->instance()->form->getComponent('customer_id')->getSearchResults('laura@'))
        ->toHaveKey($customer->id)
        ->and($page->instance()->form->getComponent('customer_id')->getSearchResults('9871112'))
        ->toHaveKey($customer->id);

    $page->fillForm([
        'service_id' => $departure->service_id,
        'date' => $departure->starts_at->tz('America/Cancun')->toDateString(),
        'adults' => 2,
        'slot' => 'd:'.$departure->id,
        'customer_id' => $customer->id,
    ])
        ->assertSchemaStateSet(['customer_name' => 'Laura Gómez', 'customer_email' => 'laura@example.com'])
        ->fillForm(['customer_phone' => '9879998877', 'channel' => 'whatsapp'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Customer::count())->toBe($before)
        ->and($customer->fresh()->phone)->toBe('9879998877')
        ->and($customer->bookings()->count())->toBe(1);
});

it('reserva un privado eligiendo solo la hora', function () {
    $service = Service::where('slug', 'el-cielo-by-private-boat')->first();
    $date = CarbonImmutable::now('America/Cancun')->addDays(5)->toDateString();

    Livewire::test(CreateBooking::class)
        ->fillForm([
            'service_id' => $service->id,
            'date' => $date,
            'adults' => 4,
            'slot' => 'p:'.CarbonImmutable::parse("{$date} 09:00", 'America/Cancun')->utc()->toIso8601String(),
            'customer_name' => 'Familia Ortiz',
            'channel' => 'phone',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Booking::whereHas('customer', fn ($q) => $q->where('name', 'Familia Ortiz'))->first()->departure->asset->name)
        ->toBe('Laúd'); // la más chica que alcanza para 4
});

it('avisa sin romper cuando la embarcación ya está ocupada', function () {
    $departure = Departure::with('service', 'asset')->first();
    $before = Departure::count();

    Livewire::test(CreateDeparture::class)
        ->fillForm([
            'service_id' => $departure->service_id,
            'asset_id' => $departure->asset_id,
            'starts_at' => $departure->starts_at->tz('America/Cancun')->format('Y-m-d H:i:s'),
        ])
        ->call('create')
        ->assertNotified('No se pudo completar');

    expect(Departure::count())->toBe($before);
});

it('registra un pago y cancela desde la reserva', function () {
    $booking = Booking::where('status', BookingStatus::Pending)->first();

    Livewire::test(ViewBooking::class, ['record' => $booking->getRouteKey()])
        ->callAction('pay', ['amount' => $booking->total_cents / 100, 'currency' => 'MXN', 'method' => 'cash'])
        ->assertNotified('Pago registrado');

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed);

    Livewire::test(ViewBooking::class, ['record' => $booking->getRouteKey()])
        ->callAction('cancel', ['reason' => 'Cierre de puerto'])
        ->assertNotified('Reserva cancelada');

    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled);
});

it('refresca el cobro y la tabla de pagos sin recargar la página', function () {
    $booking = Booking::where('status', BookingStatus::Pending)->first();
    $paidBefore = $booking->paidCents();
    $amount = intdiv($booking->balanceCents(), 2);

    $page = Livewire::test(ViewBooking::class, ['record' => $booking->getRouteKey()])
        ->callAction('pay', ['amount' => $amount / 100, 'currency' => $booking->currency->value, 'method' => 'cash'])
        ->assertDispatched('payment-recorded');

    expect($page->instance()->record->paidCents())->toBe($paidBefore + $amount)
        ->and($page->instance()->record->paidCents())->toBe($booking->fresh()->paidCents());
});

it('cancela una salida con sus reservas', function () {
    $departure = Departure::has('bookings')->where('status', DepartureStatus::Scheduled)->first();

    Livewire::test(ViewDeparture::class, ['record' => $departure->getRouteKey()])
        ->callAction('cancel', ['reason' => 'Capitanía cerró el puerto']);

    expect($departure->fresh()->status)->toBe(DepartureStatus::Cancelled)
        ->and($departure->bookings()->occupyingSeats()->count())->toBe(0)
        ->and($departure->allocation->fresh()->status->value)->toBe('released');
});

it('la agenda muestra las salidas del día elegido', function () {
    $departure = Departure::with('service')->orderBy('starts_at')->first();

    Livewire::test(FleetTimeline::class)
        ->set('date', $departure->starts_at->tz('America/Cancun')->toDateString())
        ->assertSee($departure->service->name)
        ->assertSee('Carey I');
});

it('la agenda amplía el horario para mostrar lo programado fuera de él', function () {
    $van = Asset::where('name', 'Van 1')->first();
    $date = CarbonImmutable::now('America/Cancun')->addDays(20)->toDateString();

    app(ScheduleMaintenance::class)->handle(
        $van,
        MaintenanceType::cases()[0],
        'Revisión nocturna',
        CarbonImmutable::parse("{$date} 20:41", 'America/Cancun')->utc(),
        CarbonImmutable::parse("{$date} 23:45", 'America/Cancun')->utc(),
    );

    Livewire::test(FleetTimeline::class)
        ->set('kind', 'vehicle')
        ->set('date', $date)
        ->assertSee('Revisión nocturna')
        ->assertSee('20:41–23:45');
});
