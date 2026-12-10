<?php

namespace App\Modules\Sellers\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\DocumentStatus;
use App\Modules\Sellers\Enums\DocumentType;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\FileSniffer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The applicant's side of becoming a seller: fill in the business details,
 * upload verification documents, and resubmit after a rejection.
 *
 *   (none) --apply--> pending --admin--> approved | rejected
 *   rejected --edit & resubmit--> pending
 */
class SellerOnboardingService
{
    public const DISK = 'private';

    public function __construct(private readonly Audit $audit) {}

    /**
     * Creates the application, or updates it while it's still pending, or
     * resubmits it after a rejection.
     *
     * @param  array<string, mixed>  $data  validated business details
     */
    public function submit(User $user, array $data): Seller
    {
        return DB::transaction(function () use ($user, $data) {
            $seller = Seller::where('owner_id', $user->id)->lockForUpdate()->first();

            if (! $seller) {
                $seller = new Seller(['owner_id' => $user->id, ...$data]);
                $seller->forceFill(['status' => SellerStatus::Pending])->save();
                $this->audit->record('seller.applied', $seller, ['legal_name' => $seller->legal_name], $user);

                return $seller;
            }

            if (! $seller->isEditable()) {
                throw new DomainException('application_closed', 'طلبك '.$seller->status->label().'، ولا يمكن تعديله.', 409);
            }

            $seller->fill($data);
            $changed = array_keys($seller->getDirty());

            if ($seller->status === SellerStatus::Rejected) {
                $seller->forceFill([
                    'status' => SellerStatus::Pending,
                    'rejection_reason' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);
                $seller->save();
                $this->audit->record('seller.resubmitted', $seller, ['changed' => $changed], $user);
            } elseif ($changed !== []) {
                $seller->save();
                $this->audit->record('seller.application_updated', $seller, ['changed' => $changed], $user);
            }

            return $seller;
        });
    }

    /**
     * Stores a verification file on the PRIVATE disk under a random name. The
     * name and type come from the file's content, not from what the client says.
     */
    public function addDocument(User $user, Seller $seller, UploadedFile $file, DocumentType $type): SellerDocument
    {
        $this->assertEditable($seller);
        if ($seller->documents()->count() >= (int) config('market.sellers.max_documents')) {
            throw new DomainException('too_many_documents', 'وصلت للحد الأقصى من الوثائق. احذف وثيقة قبل رفع غيرها.', 422);
        }

        [$mime, $extension] = FileSniffer::assert($file, FileSniffer::DOCUMENTS, 'file', 'الملف يجب أن يكون PDF أو صورة (JPG أو PNG).');
        $path = "sellers/{$seller->id}/".Str::uuid()->toString().'.'.$extension;
        Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path));

        try {
            $document = new SellerDocument([
                'type' => $type,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::safeName($file->getClientOriginalName(), $extension),
                'mime_type' => $mime,
                'size_bytes' => $file->getSize(),
            ]);
            $document->seller()->associate($seller);
            $document->forceFill(['status' => DocumentStatus::Pending])->save();
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }

        $this->audit->record('seller.document_uploaded', $document, ['seller_id' => $seller->id, 'type' => $type->value], $user);

        return $document;
    }

    public function removeDocument(User $user, Seller $seller, SellerDocument $document): void
    {
        if ($document->seller_id !== $seller->id) {
            throw (new ModelNotFoundException)->setModel(SellerDocument::class);
        }
        $this->assertEditable($seller);
        if ($document->status === DocumentStatus::Accepted) {
            throw new DomainException('document_accepted', 'لا يمكن حذف وثيقة تمت الموافقة عليها.', 409);
        }

        DB::transaction(function () use ($user, $seller, $document) {
            $document->delete();
            $this->audit->record('seller.document_removed', $document, ['seller_id' => $seller->id, 'type' => $document->type->value], $user);
        });
        Storage::disk($document->disk)->delete($document->path);
    }

    private function assertEditable(Seller $seller): void
    {
        if (! $seller->isEditable()) {
            throw new DomainException('application_closed', 'طلبك '.$seller->status->label().'، ولا يمكن تعديل وثائقه.', 409);
        }
    }

    /** A display name only (never used as a path): no directories, control characters or odd lengths. */
    private static function safeName(string $name, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);
        $base = trim(preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '', $base) ?? '');
        $base = mb_substr($base !== '' ? $base : 'document', 0, 120);

        return $base.'.'.$extension;
    }
}
