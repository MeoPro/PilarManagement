<section id="activity-history">
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Riwayat</p>
            <h2>Activity Log{{ $profileUser->id === auth()->id() ? ' Saya' : '' }}</h2>
        </div>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>Aktivitas</th>
                    <th>Unit</th>
                    <th>Rincian</th>
                </tr>
            </thead>
            <tbody>
                @forelse($activityLogs as $activityLog)
                    <tr>
                        <td>{{ $activityLog->occurred_at->timezone($profileUser->timezone())->format('d M Y H:i') }}</td>
                        <td>{{ $activityLog->action }}</td>
                        <td>{{ match ($activityLog->business_unit) {
                            'factory' => 'PF',
                            'bali' => 'PB',
                            default => '—',
                        } }}</td>
                        <td>{{ $activityLog->description }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Belum ada activity log.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($activityLogs->hasPages())
        {{ $activityLogs->links() }}
    @endif
</section>
