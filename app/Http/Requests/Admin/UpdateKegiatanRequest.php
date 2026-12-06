<?php

namespace App\Http\Requests\Admin;

use App\Enums\PeranKegiatan;
use App\Enums\StatusKegiatan;
use App\Models\Kegiatan;
use App\Models\KegiatanBobot;
use App\Models\LokasiKegiatan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateKegiatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Kegiatan $kegiatan */
        $kegiatan = $this->route('kegiatan');

        return $this->user()?->can('update', $kegiatan) ?? false;
    }

    protected function prepareForValidation(): void
    {
        /** @var Kegiatan $kegiatan */
        $kegiatan = $this->route('kegiatan');

        $merges = [];

        if ($this->has('judul') && is_string($this->input('judul'))) {
            $merges['judul'] = trim($this->input('judul'));
        }

        if ($this->has('lokasi_nama') && is_string($this->input('lokasi_nama'))) {
            $merges['lokasi_nama'] = trim($this->input('lokasi_nama'));
        }

        if (in_array($this->input('komsat_id'), ['', 'wilayah', '0', 0], true)) {
            $merges['komsat_id'] = null;
        }

        if (in_array($this->input('lokasi_id'), ['', 'manual', '0', 0, null], true)) {
            $merges['lokasi_id'] = null;
        } elseif (is_numeric($this->input('lokasi_id'))) {
            $lokasiId = (int) $this->input('lokasi_id');
            $merges['lokasi_id'] = $lokasiId;
            $lokasiMaster = LokasiKegiatan::query()->find($lokasiId);
            if ($lokasiMaster !== null) {
                if (! $this->exists('lokasi_nama')) {
                    $merges['lokasi_nama'] = $lokasiMaster->nama;
                }
                if (! $this->exists('latitude')) {
                    $merges['latitude'] = (string) $lokasiMaster->latitude;
                }
                if (! $this->exists('longitude')) {
                    $merges['longitude'] = (string) $lokasiMaster->longitude;
                }
                if (! $this->exists('radius_m')) {
                    $merges['radius_m'] = $lokasiMaster->radius_m;
                }
            }
        }

        foreach (['jam_mulai', 'jam_selesai'] as $timeField) {
            $val = $this->input($timeField);
            if (is_string($val) && strlen($val) >= 5 && preg_match('/^\d{2}:\d{2}:\d{2}$/', $val) === 1) {
                $merges[$timeField] = substr($val, 0, 5);
            }
        }

        foreach (['deskripsi', 'pendaftaran_dibuka_at', 'batas_daftar_at', 'kuota', 'tanggal_selesai'] as $nullableField) {
            if ($this->input($nullableField) === '') {
                $merges[$nullableField] = null;
            }
        }

        if (! $this->has('status')) {
            $merges['status'] = $kegiatan->status->value;
        }

        $bobot = $this->input('bobot');
        if (is_array($bobot)) {
            foreach (['peserta', 'panitia', 'pemateri'] as $peran) {
                if (array_key_exists($peran, $bobot) && $bobot[$peran] === '') {
                    $bobot[$peran] = null;
                }
            }
            $merges['bobot'] = $bobot;
        }

        if (! $this->has('divisi_ids')) {
            $merges['divisi_ids'] = [];
        }

        $sesiAbsensi = $this->input('sesi_absensi');
        if (is_array($sesiAbsensi) && ! empty($sesiAbsensi)) {
            $normalizedSesi = array_map(function ($sesi) {
                if (! is_array($sesi)) {
                    return $sesi;
                }

                foreach (['jam_buka', 'jam_tutup'] as $sessionTimeField) {
                    $val = $sesi[$sessionTimeField] ?? null;
                    if (is_string($val) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $val) === 1) {
                        $sesi[$sessionTimeField] = substr($val, 0, 5);
                    }
                }

                return $sesi;
            }, $sesiAbsensi);
            $merges['sesi_absensi'] = $normalizedSesi;

            $sortedSesi = $normalizedSesi;
            usort($sortedSesi, fn ($a, $b) => strcmp((string) ($a['tanggal'] ?? ''), (string) ($b['tanggal'] ?? '')));
            $first = $sortedSesi[0];
            $last = $sortedSesi[count($sortedSesi) - 1];

            if (! empty($first['tanggal']) && ! empty($first['jam_buka'])) {
                $merges['absensi_buka_at'] = "{$first['tanggal']} {$first['jam_buka']}";
            }
            if (! empty($last['tanggal']) && ! empty($last['jam_tutup'])) {
                $merges['absensi_tutup_at'] = "{$last['tanggal']} {$last['jam_tutup']}";
            }
        }

        if (! empty($merges)) {
            $this->merge($merges);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Kegiatan $kegiatan */
        $kegiatan = $this->route('kegiatan');

        $existingDivisiIds = $kegiatan->divisiTarget()->pluck('divisi.id')->all();

        $statusInput = $this->string('status')->toString();
        $requiresPublishReadiness = ! in_array($statusInput, [
            StatusKegiatan::Draft->value,
            StatusKegiatan::Dibatalkan->value,
        ], true);

        return [
            'judul' => ['required', 'string', 'max:255'],
            'deskripsi' => ['nullable', 'string', 'max:10000'],
            'komsat_id' => ['nullable', 'integer', Rule::exists('komsat', 'id')],
            'lokasi_id' => [
                'nullable',
                'integer',
                Rule::exists('lokasi_kegiatan', 'id')->where(function ($query) use ($kegiatan): void {
                    if ($kegiatan->lokasi_id !== null) {
                        $query->where(fn ($sub) => $sub->where('aktif', true)->orWhere('id', $kegiatan->lokasi_id));
                    } else {
                        $query->where('aktif', true);
                    }
                }),
            ],
            'lokasi_nama' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'between:10,1000'],
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:tanggal'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'jam_selesai' => ['required', 'date_format:H:i'],
            'absensi_buka_at' => ['required', 'date'],
            'absensi_tutup_at' => ['required', 'date', 'after:absensi_buka_at'],
            'pendaftaran_dibuka_at' => ['nullable', 'date', 'before_or_equal:absensi_tutup_at'],
            'batas_daftar_at' => ['nullable', 'date', 'before_or_equal:absensi_tutup_at'],
            'kuota' => ['nullable', 'integer', 'min:1'],
            'status' => ['required', Rule::enum(StatusKegiatan::class)],
            'sesi_absensi' => ['required', 'array', 'min:1'],
            'sesi_absensi.*.tanggal' => ['required', 'date_format:Y-m-d'],
            'sesi_absensi.*.jam_buka' => ['required', 'date_format:H:i'],
            'sesi_absensi.*.jam_tutup' => ['required', 'date_format:H:i', 'after:sesi_absensi.*.jam_buka'],
            'divisi_ids' => $requiresPublishReadiness ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'divisi_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('divisi', 'id')->where(function ($query) use ($existingDivisiIds): void {
                    $query->where('aktif', true);
                    if (! empty($existingDivisiIds)) {
                        $query->orWhereIn('id', $existingDivisiIds);
                    }
                }),
            ],
            'bobot' => ['nullable', 'array'],
            'bobot.peserta' => $requiresPublishReadiness
                ? ['required', 'integer', 'min:0', 'max:1000']
                : ['nullable', 'integer', 'min:0', 'max:1000'],
            'bobot.panitia' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'bobot.pemateri' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Kegiatan $kegiatan */
                $kegiatan = $this->route('kegiatan');

                if ($kegiatan->status === StatusKegiatan::Terkunci) {
                    $validator->errors()->add(
                        'status',
                        'Kegiatan telah terkunci sehingga parameter penting tidak dapat diubah lagi.'
                    );

                    return;
                }

                if (! $validator->errors()->has('status')) {
                    $targetStatus = StatusKegiatan::tryFrom($this->string('status')->toString());
                    if ($targetStatus !== null && $kegiatan->status === StatusKegiatan::Draft && $targetStatus === StatusKegiatan::Terbit) {
                        $validator->errors()->add(
                            'status',
                            'Penerbitan kegiatan harus dilakukan melalui aksi Terbitkan, bukan melalui formulir edit.'
                        );
                    } elseif ($targetStatus !== null && ! $kegiatan->status->canTransitionTo($targetStatus)) {
                        $validator->errors()->add(
                            'status',
                            sprintf(
                                'Perubahan status dari %s ke %s tidak mengikuti alur kerja yang diizinkan.',
                                $kegiatan->status->label(),
                                $targetStatus->label(),
                            )
                        );
                    }
                }

                $tanggal = $this->string('tanggal')->toString();
                $tanggalSelesaiRaw = $this->string('tanggal_selesai')->toString();
                $tanggalSelesai = $tanggalSelesaiRaw !== '' ? $tanggalSelesaiRaw : $tanggal;

                if (! $validator->errors()->hasAny(['jam_mulai', 'jam_selesai'])) {
                    $jamMulai = $this->string('jam_mulai')->toString();
                    $jamSelesai = $this->string('jam_selesai')->toString();
                    $isSingleDay = $tanggal === '' || $tanggalSelesaiRaw === '' || $tanggalSelesaiRaw === $tanggal;

                    if ($isSingleDay && $jamSelesai <= $jamMulai) {
                        $validator->errors()->add(
                            'jam_selesai',
                            'Jam selesai harus setelah jam mulai.'
                        );
                    }
                }

                $sesiAbsensi = $this->input('sesi_absensi');
                if (
                    ! $validator->errors()->hasAny(['tanggal', 'tanggal_selesai', 'sesi_absensi'])
                    && $tanggal !== ''
                    && is_array($sesiAbsensi)
                ) {
                    $tanggalMulai = Carbon::parse($tanggal);
                    $tanggalAkhir = Carbon::parse($tanggalSelesai);
                    $expectedDates = [];
                    for ($date = $tanggalMulai->copy(); $date->lte($tanggalAkhir); $date->addDay()) {
                        $expectedDates[] = $date->toDateString();
                    }

                    $sesiDates = array_values(array_filter(array_map(
                        fn ($sesi) => is_array($sesi) ? ($sesi['tanggal'] ?? null) : null,
                        $sesiAbsensi,
                    )));
                    sort($expectedDates);
                    sort($sesiDates);

                    if ($expectedDates !== $sesiDates) {
                        $validator->errors()->add(
                            'sesi_absensi',
                            'Sesi absensi harus mencakup tepat semua hari dari tanggal mulai hingga tanggal selesai kegiatan, tanpa kurang atau lebih.'
                        );
                    }
                }

                if (
                    ! $validator->errors()->hasAny(['pendaftaran_dibuka_at', 'batas_daftar_at'])
                    && $this->filled('pendaftaran_dibuka_at')
                    && $this->filled('batas_daftar_at')
                ) {
                    $bukaDaftar = Carbon::parse($this->string('pendaftaran_dibuka_at')->toString());
                    $batasDaftar = Carbon::parse($this->string('batas_daftar_at')->toString());

                    if ($batasDaftar->lt($bukaDaftar)) {
                        $validator->errors()->add(
                            'batas_daftar_at',
                            'Batas akhir pendaftaran harus setelah waktu pendaftaran dibuka.'
                        );
                    }
                }

                if ($kegiatan->memilikiKehadiranValid()) {
                    if (! $validator->errors()->has('latitude')) {
                        $latChanged = abs((float) $this->input('latitude') - (float) $kegiatan->latitude) > 0.0000001;
                        if ($latChanged) {
                            $validator->errors()->add(
                                'latitude',
                                'Titik koordinat lokasi tidak dapat diubah karena kegiatan sudah memiliki kehadiran valid.'
                            );
                        }
                    }

                    if (! $validator->errors()->has('longitude')) {
                        $lngChanged = abs((float) $this->input('longitude') - (float) $kegiatan->longitude) > 0.0000001;
                        if ($lngChanged) {
                            $validator->errors()->add(
                                'longitude',
                                'Titik koordinat lokasi tidak dapat diubah karena kegiatan sudah memiliki kehadiran valid.'
                            );
                        }
                    }

                    if (! $validator->errors()->has('radius_m')) {
                        $radiusChanged = (int) $this->input('radius_m') !== (int) $kegiatan->radius_m;
                        if ($radiusChanged) {
                            $validator->errors()->add(
                                'radius_m',
                                'Radius geofence tidak dapat diubah karena kegiatan sudah memiliki kehadiran valid.'
                            );
                        }
                    }

                    /** @var array<string, int> $existingBobot */
                    $existingBobot = $kegiatan->bobot()
                        ->get()
                        ->mapWithKeys(fn (KegiatanBobot $row): array => [$row->peran->value => $row->poin])
                        ->all();

                    /** @var array<string, mixed> $incomingBobot */
                    $incomingBobot = is_array($this->input('bobot')) ? $this->input('bobot') : [];

                    foreach (PeranKegiatan::cases() as $peran) {
                        if ($validator->errors()->has("bobot.{$peran->value}")) {
                            continue;
                        }

                        $oldVal = $existingBobot[$peran->value] ?? null;
                        $rawNew = $incomingBobot[$peran->value] ?? null;
                        $newVal = $rawNew !== null && $rawNew !== '' ? (int) $rawNew : null;

                        if ($oldVal !== $newVal) {
                            $validator->errors()->add(
                                "bobot.{$peran->value}",
                                'Bobot poin tidak dapat diubah karena kegiatan sudah memiliki kehadiran valid.'
                            );
                        }
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'judul.required' => 'Judul kegiatan wajib diisi.',
            'judul.max' => 'Judul kegiatan maksimal 255 karakter.',
            'deskripsi.max' => 'Deskripsi kegiatan maksimal 10.000 karakter.',
            'komsat_id.exists' => 'Penyelenggara yang dipilih tidak valid.',
            'lokasi_id.exists' => 'Lokasi master yang dipilih tidak valid atau sudah nonaktif.',
            'lokasi_nama.required' => 'Nama lokasi pelaksanaan wajib diisi.',
            'lokasi_nama.max' => 'Nama lokasi pelaksanaan maksimal 255 karakter.',
            'latitude.required' => 'Latitude lokasi wajib diisi.',
            'latitude.numeric' => 'Latitude harus berupa angka yang valid.',
            'latitude.between' => 'Latitude harus berada pada rentang -90 hingga 90.',
            'longitude.required' => 'Longitude lokasi wajib diisi.',
            'longitude.numeric' => 'Longitude harus berupa angka yang valid.',
            'longitude.between' => 'Longitude harus berada pada rentang -180 hingga 180.',
            'radius_m.required' => 'Radius geofence wajib diisi.',
            'radius_m.integer' => 'Radius geofence harus berupa bilangan bulat.',
            'radius_m.between' => 'Radius geofence harus berada antara 10 sampai 1.000 meter.',
            'tanggal.required' => 'Tanggal kegiatan wajib diisi.',
            'tanggal.date_format' => 'Format tanggal kegiatan tidak valid.',
            'tanggal_selesai.date_format' => 'Format tanggal selesai kegiatan tidak valid.',
            'tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai kegiatan.',
            'jam_mulai.required' => 'Jam mulai kegiatan wajib diisi.',
            'jam_mulai.date_format' => 'Format jam mulai kegiatan tidak valid.',
            'jam_selesai.required' => 'Jam selesai kegiatan wajib diisi.',
            'jam_selesai.date_format' => 'Format jam selesai kegiatan tidak valid.',
            'jam_selesai.after' => 'Jam selesai harus setelah jam mulai.',
            'sesi_absensi.required' => 'Jadwal sesi absensi per hari wajib diisi.',
            'sesi_absensi.array' => 'Jadwal sesi absensi per hari harus berupa daftar.',
            'sesi_absensi.min' => 'Minimal satu sesi absensi per hari wajib diisi.',
            'sesi_absensi.*.tanggal.required' => 'Tanggal sesi absensi wajib diisi.',
            'sesi_absensi.*.tanggal.date_format' => 'Format tanggal sesi absensi tidak valid.',
            'sesi_absensi.*.jam_buka.required' => 'Jam buka absensi wajib diisi.',
            'sesi_absensi.*.jam_buka.date_format' => 'Format jam buka absensi tidak valid.',
            'sesi_absensi.*.jam_tutup.required' => 'Jam tutup absensi wajib diisi.',
            'sesi_absensi.*.jam_tutup.date_format' => 'Format jam tutup absensi tidak valid.',
            'sesi_absensi.*.jam_tutup.after' => 'Jam tutup absensi harus setelah jam buka absensi.',
            'absensi_buka_at.required' => 'Waktu buka absensi wajib diisi.',
            'absensi_tutup_at.required' => 'Waktu tutup absensi wajib diisi.',
            'absensi_tutup_at.after' => 'Waktu tutup absensi harus setelah waktu buka absensi.',
            'batas_daftar_at.date' => 'Format batas pendaftaran tidak valid.',
            'batas_daftar_at.before_or_equal' => 'Batas pendaftaran tidak boleh melewati waktu tutup absensi.',
            'pendaftaran_dibuka_at.date' => 'Format waktu buka pendaftaran tidak valid.',
            'pendaftaran_dibuka_at.before_or_equal' => 'Waktu buka pendaftaran tidak boleh melewati waktu tutup absensi.',
            'kuota.integer' => 'Kuota peserta harus berupa bilangan bulat.',
            'kuota.min' => 'Kuota peserta harus bernilai positif (minimal 1).',
            'status.required' => 'Status kegiatan wajib dipilih.',
            'divisi_ids.required' => 'Minimal satu divisi target wajib dipilih untuk status kegiatan ini.',
            'divisi_ids.min' => 'Minimal satu divisi target wajib dipilih untuk status kegiatan ini.',
            'divisi_ids.*.exists' => 'Salah satu divisi target tidak valid atau sudah nonaktif.',
            'bobot.peserta.required' => 'Bobot poin untuk peran Peserta wajib diatur sebelum kegiatan diterbitkan.',
            'bobot.peserta.integer' => 'Bobot poin peserta harus berupa bilangan bulat.',
            'bobot.peserta.min' => 'Bobot poin peserta minimal 0.',
            'bobot.peserta.max' => 'Bobot poin peserta maksimal 1.000.',
            'bobot.panitia.integer' => 'Bobot poin panitia harus berupa bilangan bulat.',
            'bobot.panitia.min' => 'Bobot poin panitia minimal 0.',
            'bobot.panitia.max' => 'Bobot poin panitia maksimal 1.000.',
            'bobot.pemateri.integer' => 'Bobot poin pemateri harus berupa bilangan bulat.',
            'bobot.pemateri.min' => 'Bobot poin pemateri minimal 0.',
            'bobot.pemateri.max' => 'Bobot poin pemateri maksimal 1.000.',
        ];
    }
}
