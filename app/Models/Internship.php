<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Internship extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'full_name',
        'birth_place',
        'birth_date',
        'gender',
        'address',
        'phone',
        'email',
        'school_name',
        'education_level',
        'jurusan',
        'program_studi',
        'fakultas',
        'nim',
        'start_date',
        'end_date',
        'letter_file',
        'photo_file',
        'motivation',
        'skills',
        'status',
        'acceptance_letter_file',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class);
    }

    public function formattedPeriod(): string
    {
        if ($this->start_date && $this->end_date) {
            return \Carbon\Carbon::parse($this->start_date)->translatedFormat('d M Y')
                . ' - ' . \Carbon\Carbon::parse($this->end_date)->translatedFormat('d M Y');
        }

        return trim(($this->start_date ?? '') . ' - ' . ($this->end_date ?? ''), ' -') ?: '-';
    }
}
