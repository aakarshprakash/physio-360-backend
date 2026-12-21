<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\NoteStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Exceptions\DomainRuleViolation;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\ClinicalNote;
use App\Models\PackageLedgerEntry;
use App\Models\PackagePlan;
use App\Models\Patient;
use App\Models\Room;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\InvoiceService;
use App\Services\Clinical\ClinicalRecordService;
use App\Services\EnquiryService;
use App\Services\PatientService;
use App\Services\Scheduling\BookingRequest;
use App\Services\Scheduling\BookingService;
use App\Services\Scheduling\SlotConflict;
use App\Services\TenantProvisioner;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Faker\Factory;
use Faker\Generator;
use Illuminate\Database\Seeder;

/**
 * Pranah Advanced Physiotherapy Centre, Moonnuperiya, Kannur (pranahphysio.in).
 *
 * The clinic profile, hours, service lines and techniques come from their website.
 * The website shows no prices, packages or team, so those are placeholders:
 * shortcut: placeholder prices and staff, replace with Pranah's real fee list and team before go-live.
 *
 * Patients, visits, bills and notes are fictional sample data, created only
 * outside production. Logins (password Physio@2026):
 *   Owner / physio   nikhil@pranahphysio.test
 *   Front desk       sreeja@pranahphysio.test
 *   Patient app      rajesh.nambiar@example.com   clinic code: pranah
 */
class PranahSeeder extends Seeder
{
    public const SLUG = 'pranah';

    /** code => [name, category, minutes, price in rupees, treatments typically given] */
    private const SERVICES = [
        'ASSESS' => ['Initial assessment & consultation', 'Assessment', 45, 400, []],
        'PAIN' => ['Physiotherapy & pain management', 'General Physiotherapy', 45, 500, ['TENS', 'IFT', 'Ultrasound', 'Manual therapy', 'Postural correction']],
        'ORTHO' => ['Orthopaedic & post-surgery rehab', 'Orthopaedic Care', 45, 600, ['Joint mobilisation', 'Strengthening', 'Hot pack', 'Ultrasound', 'Mobility exercise']],
        'NEURO' => ['Neuro rehabilitation', 'Neuro Rehabilitation', 60, 700, ['Balance training', 'Gait training', 'Strengthening', 'Stretching']],
        'SPORTS' => ['Sports injury rehabilitation', 'Sports Rehabilitation', 60, 700, ['Kinesio taping', 'Strengthening', 'Cold pack', 'Manual therapy', 'Balance training']],
        'PAEDS' => ['Paediatric physiotherapy', 'Paediatric Care', 45, 600, ['Stretching', 'Balance training', 'Mobility exercise']],
        'GERI' => ['Geriatric physiotherapy', 'Geriatric Care', 45, 500, ['Balance training', 'Gait training', 'Strengthening', 'Hot pack']],
        'CPM' => ['CPM therapy (knee)', 'CPM Therapy', 30, 400, ['CPM', 'Cold pack', 'Strengthening']],
        'SHOCK' => ['Shockwave therapy', 'Shockwave Therapy', 20, 1500, []],
    ];

    /** [condition, service code, minimum age, maximum age]: conditions the website lists */
    private const CONDITIONS = [
        ['Lower back pain with sciatica (left), 4 months.', 'PAIN', 30, 60],
        ['Cervical spondylosis, neck pain radiating to the right arm.', 'PAIN', 35, 65],
        ['L4-L5 disc prolapse, conservative management.', 'PAIN', 28, 55],
        ['Plantar fasciitis (right heel).', 'PAIN', 30, 60],
        ['Right total knee replacement, 3 weeks after surgery.', 'CPM', 58, 75],
        ['Frozen shoulder (left). Type 2 diabetes.', 'ORTHO', 45, 65],
        ['Distal radius fracture, stiffness after plaster removal.', 'ORTHO', 25, 70],
        ['Spine surgery rehabilitation (lumbar fusion).', 'ORTHO', 40, 65],
        ['Post-stroke right hemiplegia, 2 months.', 'NEURO', 55, 78],
        ["Parkinson's disease, balance and gait problems.", 'NEURO', 60, 80],
        ["Bell's palsy (left), 10 days.", 'NEURO', 25, 60],
        ['ACL reconstruction (right), 6 weeks after surgery.', 'SPORTS', 18, 35],
        ['Grade 2 ankle sprain, plays football.', 'SPORTS', 16, 30],
        ['Tennis elbow (right).', 'SPORTS', 30, 50],
        ['Developmental delay.', 'PAEDS', 2, 6],
        ['Cerebral palsy (spastic diplegia).', 'PAEDS', 4, 12],
        ['Knee osteoarthritis, both knees.', 'GERI', 60, 80],
        ['Fall prevention and balance, osteoporosis.', 'GERI', 65, 85],
        ['Deconditioning after a hospital stay.', 'GERI', 65, 85],
    ];

    private const TOWNS = ['Moonnuperiya', 'Kannur', 'Chakkarakkal', 'Peralassery', 'Anjarakandy', 'Kuthuparamba', 'Thalassery', 'Mattannur'];

    private const MALE = ['Rajesh', 'Shameer', 'Prakashan', 'Anoop', 'Muhammed Ashraf', 'Vinod', 'Sajeev', 'Rahul', 'Nidhin', 'Abdul Rasheed', 'Sreejith', 'Babu', 'Aadhil', 'Jithin', 'Kunhikrishnan', 'Arjun'];

    private const FEMALE = ['Sreelatha', 'Shabna', 'Remya', 'Fathimath Suhra', 'Bindu', 'Anitha', 'Divya', 'Sajitha', 'Neethu', 'Ayisha', 'Lathika', 'Sneha', 'Haritha', 'Prasanna', 'Rasiya', 'Devika'];

    private const SURNAMES = ['Nambiar', 'K', 'P', 'Kannoth', 'T V', 'Mavila', 'C H', 'Puthiyaveettil', 'K V', 'Kunhiraman', 'P P', 'M'];

    private Generator $faker;

    public function __construct(
        private readonly TenantProvisioner $provisioner,
        private readonly TenantContext $context,
        private readonly PatientService $patients,
        private readonly BookingService $booking,
        private readonly InvoiceService $invoices,
        private readonly ClinicalRecordService $records,
    ) {
        $this->faker = Factory::create('en_IN');
        $this->faker->seed(2026); // the same sample data every run
    }

    public function run(): void
    {
        config(['queue.default' => 'sync', 'mail.default' => 'array']);

        if (Tenant::query()->where('slug', self::SLUG)->exists()) {
            $this->command?->warn('Pranah clinic already present; skipping.');

            return;
        }

        $tenant = $this->provisioner->provision(
            ['name' => 'Pranah Advanced Physiotherapy Centre', 'slug' => self::SLUG, 'country_code' => 'IN', 'currency_code' => 'INR',
                'timezone' => 'Asia/Kolkata', 'email' => 'pranahphysio@gmail.com', 'phone' => '+91 95671 42288',
                'branch_name' => 'Moonnuperiya', 'branch_code' => 'MNP', 'city' => 'Kannur'],
            ['name' => 'Dr. Nikhil Raj', 'email' => 'nikhil@pranahphysio.test', 'password' => DemoSeeder::PASSWORD, 'title' => 'Physiotherapist', 'is_practitioner' => true],
        );

        $this->context->run($tenant, function (Tenant $tenant) {
            $branch = $this->setUpClinic($tenant);
            [$nikhil, $fathima, $arun, $sreeja] = $this->setUpTeam($branch);

            if (app()->isProduction()) {
                return; // a real clinic starts without sample patients
            }

            $byService = ['PAIN' => [$nikhil, $arun], 'ORTHO' => [$nikhil, $arun], 'CPM' => [$nikhil], 'SPORTS' => [$nikhil], 'NEURO' => [$fathima], 'PAEDS' => [$fathima], 'GERI' => [$arun]];
            $patients = $this->createPatients($branch, $byService);
            $this->sellPackages($branch, $patients, $sreeja);
            $this->createVisits($tenant, $branch, [$nikhil, $fathima, $arun], $patients, $sreeja);
            $this->createEnquiries($branch, $sreeja);
        });
    }

    private function setUpClinic(Tenant $tenant): Branch
    {
        $tenant->update([
            'legal_name' => 'Pranah Advanced Physiotherapy Centre', // the site names no legal entity, only "A Wetest Group concern"
            'address' => 'Moonnuperiya, Kannur, Kerala',
            'settings' => array_merge($tenant->settings ?? [], [
                'weekly_off_days' => [0],
                'online_booking' => ['enabled' => true, 'mode' => 'request', 'min_lead_minutes' => 120, 'max_days_ahead' => 30, 'allow_practitioner_choice' => true,
                    'intro' => 'Book a session at Pranah Advanced Physiotherapy Centre, Moonnuperiya. We are open Monday to Saturday, 9 AM to 7 PM, and will confirm by phone or WhatsApp.'],
                'invoice' => ['terms' => 'Payment is due on the day of the session unless agreed otherwise. Package sessions are valid for the period stated.',
                    'footer_note' => 'Thank you for choosing Pranah Physiotherapy. Move Better, Live Healthier.', 'signatory' => 'Dr. Nikhil Raj'],
            ]),
        ]);

        $branch = Branch::query()->where('code', 'MNP')->firstOrFail();
        $branch->update(['address' => 'Moonnuperiya, Kannur, Kerala', 'phone' => '+91 95671 42288']);

        // Treatment bays and the exercise room, as in the website's gallery.
        $rooms = Room::query()->where('branch_id', $branch->id)->orderBy('id')->get();
        foreach (['Treatment Bay 1', 'Treatment Bay 2', 'Exercise Room'] as $i => $name) {
            $rooms->get($i)?->update(['name' => $name]);
        }
        Room::query()->create(['branch_id' => $branch->id, 'name' => 'Electrotherapy Bay']);

        // Pranah's own service lines replace the starter catalog, which nothing uses yet in a new clinic.
        PackagePlan::query()->delete();
        Service::query()->delete();
        $colors = ['#2F6FB3', '#3E8E76', '#D9534F', '#8A63D2', '#E0A030', '#2B9AA8', '#4C7BD9', '#7A8B99', '#B5651D'];
        foreach (array_keys(self::SERVICES) as $i => $code) {
            [$name, $category, $minutes, $price] = self::SERVICES[$code];
            Service::query()->create([
                'code' => $code, 'name' => $name, 'category' => $category, 'duration_minutes' => $minutes,
                'price_minor' => $price * 100, 'color' => $colors[$i],
                'is_active' => $code !== 'SHOCK', // "coming soon" on the website
                'online_bookable' => ! in_array($code, ['SHOCK', 'CPM'], true), // CPM only after assessment
            ]);
        }

        $services = Service::query()->pluck('id', 'code');
        foreach ([
            ['Pain relief course · 6 sessions', 'PAIN', 6, 2_800, 45],
            ['Orthopaedic rehab · 10 sessions', 'ORTHO', 10, 5_500, 90],
            ['Neuro rehab · 12 sessions', 'NEURO', 12, 7_800, 120],
        ] as [$name, $code, $sessions, $price, $days]) {
            PackagePlan::query()->create(['name' => $name, 'service_id' => $services[$code], 'sessions_count' => $sessions, 'price_minor' => $price * 100, 'validity_days' => $days]);
        }

        return $branch;
    }

    /** @return array{User, User, User, User} */
    private function setUpTeam(Branch $branch): array
    {
        $nikhil = User::query()->where('email', 'nikhil@pranahphysio.test')->firstOrFail();
        $nikhil->update(['specialization' => 'Orthopaedic & Sports Rehab', 'color' => '#2F6FB3']);

        $fathima = $this->staff('Dr. Fathima Shirin', 'fathima@pranahphysio.test', Role::Therapist, $branch, true, '#8A63D2', 'Neuro & Paediatric Rehab');
        $arun = $this->staff('Dr. Arun Kumar P', 'arun@pranahphysio.test', Role::Therapist, $branch, true, '#3E8E76', 'Geriatric & General Physiotherapy');
        $sreeja = $this->staff('Sreeja M', 'sreeja@pranahphysio.test', Role::Receptionist, $branch, false, '#E0A030');

        foreach ([$fathima, $arun] as $therapist) {
            $this->provisioner->defaultWorkingHours($therapist, $branch); // Mon-Sat 9-1 and 2-7, the clinic's hours
        }

        return [$nikhil, $fathima, $arun, $sreeja];
    }

    private function staff(string $name, string $email, Role $role, Branch $branch, bool $practitioner, string $color, ?string $specialization = null): User
    {
        $user = new User([
            'name' => $name, 'email' => $email, 'is_practitioner' => $practitioner, 'color' => $color,
            'title' => $practitioner ? 'Physiotherapist' : $role->label(), 'specialization' => $specialization,
            'phone' => $this->mobile(),
        ]);
        $user->password = DemoSeeder::PASSWORD;
        $user->save();
        $user->branches()->sync([$branch->id => ['tenant_id' => $user->tenant_id]]);
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * @param  array<string, list<User>>  $byService  who treats each service line
     * @return list<array{patient: Patient, service: string, therapist: User}>
     */
    private function createPatients(Branch $branch, array $byService): array
    {
        $rows = [];
        for ($i = 0; $i < 36; $i++) {
            [$condition, $service, $minAge, $maxAge] = self::CONDITIONS[$i % count(self::CONDITIONS)];
            $female = $i % 2 === 1;
            $first = ($female ? self::FEMALE : self::MALE)[intdiv($i, 2) % 16];
            $last = self::SURNAMES[$i % count(self::SURNAMES)];
            $age = $this->faker->numberBetween($minAge, $maxAge);
            $town = self::TOWNS[$i % count(self::TOWNS)];
            $therapist = $byService[$service][$i % count($byService[$service])];

            $patient = $this->patients->create([
                'first_name' => $first, 'last_name' => $last, 'gender' => $female ? 'female' : 'male',
                'date_of_birth' => now()->subYears($age)->subDays($this->faker->numberBetween(0, 360))->toDateString(),
                'phone' => $this->mobile(),
                'email' => $i === 0 ? 'rajesh.nambiar@example.com' : ($i % 4 === 0 ? 'patient'.$i.'@example.com' : null),
                'city' => $town, 'address' => "{$town}, Kannur, Kerala",
                'occupation' => $age < 18 ? 'Student' : ($age >= 60 ? 'Retired' : ['Teacher', 'Gulf returnee', 'Shop owner', 'Bank staff', 'Driver', 'Nurse', 'Farmer', 'IT professional'][$i % 8]),
                'referred_by' => ['Self', 'District Hospital, Kannur', 'Orthopaedic surgeon', 'Friend', 'Website', 'WhatsApp'][$i % 6],
                'medical_history' => $condition,
                'primary_branch_id' => $branch->id, 'primary_practitioner_id' => $therapist->id,
            ]);

            $rows[] = ['patient' => $patient, 'service' => $service, 'therapist' => $therapist];
        }

        $rows[0]['patient']->forceFill(['portal_enabled' => true, 'portal_password' => DemoSeeder::PASSWORD])->save();

        return $rows;
    }

    /** Two patients on packages, bought four weeks ago. */
    private function sellPackages(Branch $branch, array $patients, User $frontDesk): void
    {
        $bought = CarbonImmutable::now('Asia/Kolkata')->subDays(28)->toDateString();
        foreach (['ORTHO', 'NEURO'] as $code) {
            $row = collect($patients)->firstWhere('service', $code);
            $plan = PackagePlan::query()->where('service_id', Service::query()->where('code', $code)->value('id'))->firstOrFail();

            $invoice = $this->invoices->createDraft(['patient_id' => $row['patient']->id, 'branch_id' => $branch->id, 'items' => [['package_plan_id' => $plan->id]]], $frontDesk->id);
            $invoice = $this->invoices->post($invoice, $frontDesk->id, $bought);
            $this->invoices->recordPayment($invoice->refresh(), $invoice->total_minor, PaymentMethod::Upi, ['received_by' => $frontDesk->id]);
        }
    }

    /** Four weeks of visits and one week ahead, Monday to Saturday. */
    private function createVisits(Tenant $tenant, Branch $branch, array $therapists, array $patients, User $frontDesk): void
    {
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
        $now = CarbonImmutable::now($tenant->timezone);
        $services = Service::query()->get()->keyBy('code');
        $rooms = Room::query()->where('branch_id', $branch->id)->get();
        $times = ['09:00', '10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00', '18:00'];

        for ($d = -28; $d <= 7; $d++) {
            $day = $today->addDays($d);
            if ($day->dayOfWeek === 0) {
                continue; // closed on Sundays
            }

            foreach ($therapists as $therapist) {
                $theirs = array_values(array_filter($patients, fn ($row) => $row['therapist']->is($therapist)));
                foreach ($this->faker->randomElements($times, $this->faker->numberBetween(3, 6)) as $time) {
                    $row = $theirs[$this->faker->numberBetween(0, count($theirs) - 1)];
                    $service = $services[$this->faker->numberBetween(1, 10) === 1 ? 'ASSESS' : $row['service']];
                    $start = $day->setTimeFromTimeString($time);
                    $appointment = $this->book($row['patient'], $therapist, $branch, $start, $service, $rooms[$this->faker->numberBetween(0, $rooms->count() - 1)]);
                    if (! $appointment) {
                        continue;
                    }

                    if ($start->greaterThan($now)) {
                        if ($this->faker->numberBetween(1, 2) === 1) {
                            $this->booking->transition($appointment, AppointmentStatus::Confirmed, null, $frontDesk->id);
                        }

                        continue;
                    }

                    $roll = $this->faker->numberBetween(1, 100);
                    $status = $roll <= 85 ? AppointmentStatus::Completed : ($roll <= 93 ? AppointmentStatus::Cancelled : AppointmentStatus::NoShow);
                    $this->advance($appointment, $status, $therapist);
                    if ($status === AppointmentStatus::Completed) {
                        $this->bill($appointment, $frontDesk);
                        if ($this->faker->numberBetween(1, 100) <= 70) {
                            $this->note($appointment, $therapist, $service->code, $d);
                        }
                    }
                }
            }
        }
    }

    private function book(Patient $patient, User $therapist, Branch $branch, CarbonImmutable $start, Service $service, ?Room $room): ?Appointment
    {
        try {
            return $this->booking->book(new BookingRequest(
                patientId: $patient->id, practitionerId: $therapist->id, branchId: $branch->id, localStart: $start,
                durationMinutes: $service->duration_minutes, timezone: $branch->effectiveTimezone(), roomId: $room?->id, serviceId: $service->id,
            ), $therapist->id);
        } catch (SlotConflict|DomainRuleViolation) {
            return null; // patient or room already busy then: skip the slot
        }
    }

    private function advance(Appointment $appointment, AppointmentStatus $target, User $actor): void
    {
        $path = match ($target) {
            AppointmentStatus::Completed => [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::InProgress, AppointmentStatus::Completed],
            AppointmentStatus::Cancelled => [AppointmentStatus::Cancelled],
            default => [AppointmentStatus::NoShow],
        };
        foreach ($path as $status) {
            $appointment = $this->booking->transition($appointment, $status, $status === AppointmentStatus::Cancelled ? 'Patient unwell' : null, $actor->id);
        }
    }

    private function bill(Appointment $appointment, User $frontDesk): void
    {
        if (PackageLedgerEntry::query()->where('appointment_id', $appointment->id)->exists()) {
            return; // covered by the patient's package
        }

        $service = Service::query()->find($appointment->service_id);
        $invoice = $this->invoices->createDraft(['patient_id' => $appointment->patient_id, 'branch_id' => $appointment->branch_id, 'items' => [[
            'service_id' => $service->id, 'appointment_id' => $appointment->id,
            'description' => $service->name.' · '.$appointment->local_starts_at->format('d M Y'),
        ]]], $frontDesk->id);
        $invoice = $this->invoices->post($invoice, $frontDesk->id, $appointment->local_starts_at->toDateString());

        // Most pay at the desk (UPI or cash); a few leave a balance for the reminders page.
        if ($this->faker->numberBetween(1, 100) <= 85) {
            $this->invoices->recordPayment($invoice->refresh(), $invoice->total_minor, [PaymentMethod::Upi, PaymentMethod::Upi, PaymentMethod::Cash][$this->faker->numberBetween(0, 2)],
                ['received_by' => $frontDesk->id, 'received_at' => $appointment->ends_at]);
        }
    }

    private function note(Appointment $appointment, User $therapist, string $serviceCode, int $dayOffset): void
    {
        $options = self::SERVICES[$serviceCode][4];
        $options = $this->faker->shuffle($options);
        $pain = $this->faker->numberBetween(2, 7);

        $note = new ClinicalNote([
            'appointment_id' => $appointment->id,
            'subjective' => "Pain {$pain}/10. ".['Feels a little better since the last visit.', 'Some stiffness in the mornings.', 'Managing the home exercises.', 'Pain eased after the last session.'][$this->faker->numberBetween(0, 3)],
            'objective' => ['Range of movement improving.', 'Tolerated exercises well.', 'Mild tenderness on palpation.', 'Gait steadier with less support.'][$this->faker->numberBetween(0, 3)],
            'assessment' => 'Progressing as expected.',
            'plan' => 'Continue the plan and home exercise programme. Review next session.',
            'pain_score' => $pain,
            'treatments' => array_slice($options, 0, $this->faker->numberBetween(2, 3)),
        ]);
        $note->patient_id = $appointment->patient_id;
        $note->author_id = $therapist->id;
        $note->status = NoteStatus::Draft;
        $note->created_at = $appointment->ends_at;
        $note->save();

        if ($dayOffset < -1) {
            $this->records->signNote($note, $therapist);
        }
    }

    /** Enquiries arrive mostly by WhatsApp: the website's contact form opens WhatsApp. */
    private function createEnquiries(Branch $branch, User $frontDesk): void
    {
        $service = app(EnquiryService::class);
        foreach ([
            ['Sudheer K', '+91 97456 11020', 'whatsapp', 'Lower back pain and sciatica'],
            ['Jameela P', '+91 94471 22031', 'whatsapp', 'Knee osteoarthritis, mother aged 68'],
            ['Akhil T V', '+91 90612 33042', 'website', 'Ankle sprain from football'],
            ['Rethi Nambiar', '+91 95447 44053', 'phone', 'Asking when shockwave therapy will be available'],
            ['Haris C H', '+91 81295 55064', 'walk_in', 'Stroke rehab for his father'],
        ] as [$name, $phone, $source, $interest]) {
            $service->create(['branch_id' => $branch->id, 'name' => $name, 'phone' => $phone, 'source' => $source, 'interest' => $interest, 'assigned_to' => $frontDesk->id],
                $source === 'website' ? null : $frontDesk->id);
        }
    }

    private function mobile(): string
    {
        return sprintf('+91 9%04d %05d', $this->faker->numberBetween(4000, 9999), $this->faker->numberBetween(10000, 99999));
    }
}
