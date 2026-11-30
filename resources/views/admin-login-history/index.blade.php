<x-app-layout>
    <x-slot name="header">Riwayat Login Admin</x-slot>

    <div class="max-w-7xl mx-auto">
        <div class="mb-6">
            <p class="text-xs font-semibold tracking-widest text-lime-400 uppercase">Keamanan Akun</p>
            <h1 class="mt-1 text-2xl font-bold text-white">Riwayat Login Admin</h1>
            <p class="mt-2 text-sm text-gray-400">Catatan login admin yang berhasil setelah verifikasi OTP.</p>
        </div>

        <div class="overflow-hidden rounded-xl border border-gray-800 bg-gray-900 shadow-xl">
            <form method="GET" action="{{ route('admin-login-history.index') }}" class="flex flex-wrap items-end gap-3 border-b border-gray-800 p-4">
                <label class="flex flex-col gap-1 text-xs text-gray-400">
                    Dari tanggal
                    <input type="date" name="date_from" value="{{ request('date_from') }}" class="rounded-lg border border-gray-700 bg-gray-950 p-2.5 text-sm text-white">
                </label>
                <label class="flex flex-col gap-1 text-xs text-gray-400">
                    Sampai tanggal
                    <input type="date" name="date_to" value="{{ request('date_to') }}" class="rounded-lg border border-gray-700 bg-gray-950 p-2.5 text-sm text-white">
                </label>
                <label class="flex flex-col gap-1 text-xs text-gray-400">
                    Admin
                    <select name="admin_id" class="min-w-48 rounded-lg border border-gray-700 bg-gray-950 p-2.5 text-sm text-white">
                        <option value="">Semua admin</option>
                        @foreach($admins as $admin)
                            <option value="{{ $admin->id }}" {{ request('admin_id') == $admin->id ? 'selected' : '' }}>
                                {{ $admin->name }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="rounded-lg bg-lime-500 px-4 py-2.5 text-sm font-semibold text-black transition hover:bg-lime-400">
                    <i class="ph ph-funnel mr-1"></i> Filter
                </button>
                @if(request()->filled('admin_id') || request()->filled('date_from') || request()->filled('date_to'))
                    <a href="{{ route('admin-login-history.index') }}" class="rounded-lg bg-gray-700 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-gray-600">Reset</a>
                @endif
            </form>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-800 bg-gray-950/60 text-xs uppercase tracking-wider text-gray-400">
                        <tr>
                            <th class="px-6 py-4 font-semibold">Waktu Login</th>
                            <th class="px-6 py-4 font-semibold">Admin</th>
                            <th class="px-6 py-4 font-semibold">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800/60">
                        @forelse($logs as $log)
                            <tr class="transition hover:bg-gray-950/40">
                                <td class="whitespace-nowrap px-6 py-4">
                                    <div class="font-medium text-white">{{ $log->created_at->format('d M Y') }}</div>
                                    <div class="text-xs text-gray-500">{{ $log->created_at->format('H:i:s') }}</div>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-white">{{ $log->user->name }}</div>
                                    <div class="text-xs text-gray-500">{{ $log->user->email }}</div>
                                </td>
                                <td class="px-6 py-4">
                                    <span class="inline-flex items-center gap-1 rounded-full border border-green-500/20 bg-green-500/10 px-2.5 py-1 text-xs font-medium text-green-400">
                                        <i class="ph ph-check-circle"></i> Berhasil
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="px-6 py-14 text-center">
                                    <i class="ph ph-clock-counter-clockwise mb-2 block text-3xl text-gray-600"></i>
                                    <p class="font-medium text-white">Belum ada riwayat login admin</p>
                                    <p class="mt-1 text-sm text-gray-500">Login admin yang berhasil akan tercatat di sini.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($logs->hasPages())
                <div class="border-t border-gray-800 px-6 py-4">
                    {{ $logs->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
