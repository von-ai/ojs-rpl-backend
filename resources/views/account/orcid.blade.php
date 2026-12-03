@extends('layouts.auth')

@section('title', 'Akun ORCID | BRIDA Makassar')

@section('content')
<div class="w-full max-w-md mx-auto my-auto">
    <div class="bg-white rounded-2xl border border-outline-variant shadow-sm p-5 sm:p-8">
        <h1 class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight mb-1.5">Akun ORCID</h1>
        <p class="text-xs sm:text-sm text-gray-500 leading-relaxed mb-6">
            Tautkan ORCID iD Anda untuk membuktikan identitas sebagai peneliti dan masuk tanpa kata sandi.
            SIRIDA hanya menyimpan ORCID iD dan nama Anda, tanpa token akses.
        </p>

        @if (session('status'))
            <x-alert type="success" class="mb-5">{{ session('status') }}</x-alert>
        @endif
        @if (session('error'))
            <x-alert type="error" class="mb-5">{{ session('error') }}</x-alert>
        @endif

        @if ($connection)
            <div class="rounded-lg border border-outline-variant p-4 mb-5">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Tertaut</p>
                <a href="{{ $connection->url() }}" target="_blank" rel="noopener noreferrer" class="block mt-1 font-mono text-sm font-bold text-brand-maroon hover:underline">
                    {{ $connection->orcid_id }}
                </a>
                @if ($connection->display_name)
                    <p class="text-xs text-gray-600 mt-1">{{ $connection->display_name }}</p>
                @endif
                <p class="text-[11px] text-gray-500 mt-1">Diverifikasi {{ $connection->verified_at->translatedFormat('d F Y H:i') }}</p>
            </div>
            <form method="POST" action="{{ route('orcid.unlink') }}" onsubmit="return confirm('Putuskan tautan ORCID iD dari akun ini?')">
                @csrf
                @method('DELETE')
                <x-button type="submit">Putuskan tautan</x-button>
            </form>
        @elseif ($configured)
            <a href="{{ route('orcid.link') }}" class="inline-flex w-full items-center justify-center rounded-lg bg-brand-maroon px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-maroon-hover transition">
                Tautkan ORCID iD
            </a>
        @else
            <x-alert type="error">Integrasi ORCID belum diaktifkan oleh administrator.</x-alert>
        @endif

        <div class="mt-6 pt-5 text-center text-xs">
            <a href="{{ route('dashboard') }}" class="font-bold text-brand-maroon hover:underline">Kembali ke dasbor</a>
        </div>
    </div>
</div>
@endsection
