<?php

namespace App\Http\Controllers\Api\Staff;

use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConsentSignatureResource;
use App\Http\Resources\ConsentTemplateResource;
use App\Http\Resources\DocumentResource;
use App\Models\ConsentSignature;
use App\Models\ConsentTemplate;
use App\Models\Document;
use App\Models\Patient;
use App\Services\Clinical\ConsentService;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Patient files (reports, imaging, referrals) and e-signed consent forms.
 * Files live on the private disk and are only streamed after authorisation.
 *
 * @tags Staff · Documents & consent
 */
class DocumentController extends Controller
{
    public const MAX_UPLOAD_KB = 20480; // 20 MB

    public const CATEGORIES = ['report', 'imaging', 'referral', 'prescription', 'insurance', 'consent', 'identity', 'other'];

    /** Only staff who may read clinical records (clinical.view) see these; the front desk handles the rest. */
    public const CLINICAL_CATEGORIES = ['report', 'imaging', 'referral', 'prescription'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Patient $patient): AnonymousResourceCollection
    {
        Gate::authorize('view', $patient);

        return DocumentResource::collection(
            Document::query()->where('patient_id', $patient->id)
                ->when(Gate::denies('viewClinical', $patient), fn ($q) => $q->whereNotIn('category', self::CLINICAL_CATEGORIES))
                ->with('uploader:id,name')->latest()->get()
        );
    }

    public function store(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('update', $patient);

        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB, 'mimes:pdf,jpg,jpeg,png,webp,heic,doc,docx'],
            'category' => ['required', Rule::in(DocumentController::CATEGORIES)],
        ]);
        $this->authorizeCategory($data['category'], $patient);

        $file = $data['file'];
        app(SubscriptionService::class)->assertStorageRoom(app(TenantContext::class)->require(), (int) $file->getSize());
        $path = $file->storeAs(
            'tenants/'.$patient->tenant_id.'/patients/'.$patient->id,
            Str::uuid().'.'.$file->extension(),
            config('filesystems.private_disk'),
        );

        $document = Document::query()->create([
            'patient_id' => $patient->id,
            'uploaded_by' => $request->user()->id,
            'category' => $data['category'],
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'path' => $path,
            'mime' => $file->getMimeType() ?? 'application/octet-stream',
            'size' => $file->getSize(),
        ]);

        return (new DocumentResource($document->load('uploader:id,name')))->response()->setStatusCode(201);
    }

    public function download(Document $document): StreamedResponse
    {
        Gate::authorize('view', $document->patient);
        $this->authorizeCategory($document->category, $document->patient);
        $this->audit->record('downloaded', $document);

        return Storage::disk(config('filesystems.private_disk'))->download($document->path, $document->original_name, [
            'Content-Type' => $document->mime,
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Profile photo (identification at the front desk and in the mobile app). */
    public function photo(Patient $patient): StreamedResponse
    {
        Gate::authorize('view', $patient);
        abort_unless($patient->photo_path && Storage::disk(config('filesystems.private_disk'))->exists($patient->photo_path), 404);
        $this->audit->viewed($patient);

        return Storage::disk(config('filesystems.private_disk'))->response($patient->photo_path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function uploadPhoto(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('update', $patient);
        $data = $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);
        app(SubscriptionService::class)->assertStorageRoom(app(TenantContext::class)->require(), (int) $data['photo']->getSize());

        $disk = Storage::disk(config('filesystems.private_disk'));
        $old = $patient->photo_path;
        $path = $data['photo']->storeAs('tenants/'.$patient->tenant_id.'/patients/'.$patient->id, 'photo-'.Str::uuid().'.'.$data['photo']->extension(), config('filesystems.private_disk'));
        $patient->forceFill(['photo_path' => $path])->save();
        if ($old) {
            $disk->delete($old);
        }

        return response()->json(['data' => ['photo_url' => '/api/patients/'.$patient->id.'/photo?v='.substr(hash('xxh3', $path), 0, 8)]]);
    }

    public function deletePhoto(Patient $patient): JsonResponse
    {
        Gate::authorize('update', $patient);
        if ($patient->photo_path) {
            Storage::disk(config('filesystems.private_disk'))->delete($patient->photo_path);
            $patient->forceFill(['photo_path' => null])->save();
        }

        return response()->json(null, 204);
    }

    public function destroy(Document $document): JsonResponse
    {
        Gate::authorize('update', $document->patient);
        $this->authorizeCategory($document->category, $document->patient);
        abort_if($document->category === 'consent', 422, 'Consent documents cannot be deleted.');

        Storage::disk(config('filesystems.private_disk'))->delete($document->path);
        $document->delete();

        return response()->json(null, 204);
    }

    /** Signed consents plus active templates the patient has not yet signed. */
    public function consents(Patient $patient): JsonResponse
    {
        Gate::authorize('view', $patient);

        $signed = ConsentSignature::query()->where('patient_id', $patient->id)->with('witness:id,name')->latest('signed_at')->get();
        $signedVersions = $signed->map(fn ($s) => $s->consent_template_id.':'.$s->template_version)->all();

        $pending = ConsentTemplate::query()->where('is_active', true)->get()
            ->reject(fn ($t) => in_array($t->id.':'.$t->version, $signedVersions, true))
            ->values();

        return response()->json(['data' => [
            'signed' => ConsentSignatureResource::collection($signed),
            'pending' => ConsentTemplateResource::collection($pending),
        ]]);
    }

    /** Sign in clinic on a tablet; the staff member is recorded as witness. The patient signs, so viewing rights suffice. */
    public function signConsent(Request $request, Patient $patient, ConsentService $consents): JsonResponse
    {
        Gate::authorize('view', $patient);

        $data = $request->validate([
            'consent_template_id' => ['required', 'integer'],
            'signature' => ['required', 'string', 'max:800000'],
            'signer_name' => ['required', 'string', 'max:128'],
            'signer_relationship' => ['required', 'in:self,parent,guardian,spouse,other'],
        ]);

        $signature = $consents->sign(
            $patient,
            ConsentTemplate::query()->findOrFail($data['consent_template_id']),
            $data['signature'],
            $data['signer_name'],
            $data['signer_relationship'],
            'clinic',
            $request->user()->id,
            $request,
        );

        return (new ConsentSignatureResource($signature->load('witness:id,name')))->response()->setStatusCode(201);
    }

    private function authorizeCategory(string $category, Patient $patient): void
    {
        if (in_array($category, self::CLINICAL_CATEGORIES, true)) {
            Gate::authorize('viewClinical', $patient);
        }
    }

    public function consentSignature(ConsentSignature $signature): StreamedResponse
    {
        Gate::authorize('view', $signature->patient);
        $this->audit->viewed($signature);

        return Storage::disk(config('filesystems.private_disk'))->response($signature->signature_path, 'signature.png', [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
