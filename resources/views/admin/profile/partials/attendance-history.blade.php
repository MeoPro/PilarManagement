<section id="attendance-history">
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Riwayat</p>
            <h2>Absensi Kanban</h2>
        </div>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Sesi</th>
                    <th>Absen pulang</th>
                    <th>Foto bukti</th>
                </tr>
            </thead>
            <tbody>
                @forelse($attendances as $attendance)
                    <tr>
                        <td>{{ $attendance->attendance_date->format('d M Y') }}</td>
                        <td>
                            {{ $attendance->attendance_session === 'morning' ? 'Pagi' : ($attendance->attendance_session === 'afternoon' ? 'Siang' : '—') }}
                        </td>
                        <td>
                            {{ $attendance->checked_out_at
                                ? $attendance->checked_out_at->timezone($profileUser->timezone())->format('H:i')
                                : 'Belum absen pulang' }}
                        </td>
                        <td>
                            @foreach(['morning' => 'Pagi', 'afternoon' => 'Siang'] as $session => $label)
                                @for($photoNumber = 1; $photoNumber <= 2; $photoNumber++)
                                    @if($attendance->sessionPhotoPath($session, $photoNumber))
                                        <a
                                            href="{{ route('kanban.attendance.session-photos.show', [$attendance, $session, $photoNumber]) }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >Foto {{ $label }} {{ $photoNumber }}</a>
                                    @endif
                                @endfor
                            @endforeach
                            @if(!$attendance->morning_photo_one_path && !$attendance->morning_photo_two_path && !$attendance->afternoon_photo_one_path && !$attendance->afternoon_photo_two_path)
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">Belum ada riwayat absensi Kanban.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($attendances->hasPages())
        {{ $attendances->links() }}
    @endif
</section>
