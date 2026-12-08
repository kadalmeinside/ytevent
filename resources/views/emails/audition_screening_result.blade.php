<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $isPassed ? 'Berkas Disahkan & Digital Pass Aktif' : 'Perlu Revisi Berkas Audisi' }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #F8FAFC; margin: 0; padding: 10px 6px; color: #0F172A;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 680px; width: 100%; margin: 0 auto; background-color: #FFFFFF; border-radius: 14px; border: 1px solid #E2E8F0; overflow: hidden;">
        <tr>
            <td style="background: {{ $isPassed ? 'linear-gradient(135deg, #16A34A, #15803D)' : 'linear-gradient(135deg, #E11D48, #BE123C)' }}; padding: 20px 18px; color: #FFFFFF;">
                <div style="font-size: 19px; font-weight: 800;">YTEvent Football</div>
                <div style="font-size: 12px; opacity: 0.9; margin-top: 2px;">
                    {{ $isPassed ? 'Screening Berkas Sah: Digital Pass Resmi Aktif' : 'Status Screening: Perlu Revisi Berkas' }}
                </div>
            </td>
        </tr>
        <tr>
            <td style="padding: 20px 18px;">
                <h1 style="font-size: 18px; font-weight: 700; color: #0F172A; margin: 0 0 12px 0;">
                    Halo, Orang Tua / Wali {{ $participant->full_name }}!
                </h1>

                @if ($isPassed)
                    <p style="font-size: 14px; line-height: 1.6; color: #475569; margin: 0 0 20px 0;">
                        Selamat! Seluruh berkas keabsahan peserta telah <strong>DISAHKAN (LOLOS SCREENING)</strong> oleh panitia. <strong>Digital Pass (E-Tiket)</strong> peserta kini resmi aktif dan dapat digunakan untuk presensi gerbang saat pelaksanaan event.
                    </p>
                    <div style="background-color: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 12px; padding: 20px; margin-bottom: 24px;">
                        <div style="font-size: 14px; color: #14532D; line-height: 1.7;">
                            Event: <strong>{{ $eventName }}</strong><br>
                            Nama Peserta: <strong>{{ $participant->full_name }}</strong><br>
                            No. Registrasi: <strong style="font-family: monospace;">{{ $participant->registration_number }}</strong><br>
                            Kode Screening / Pass: <strong style="font-family: monospace;">{{ $participant->screening_code }}</strong><br>
                            @if ($participant->bib_number)
                                Nomor BIB: <strong style="font-family: monospace;">#{{ $participant->bib_number }}</strong><br>
                            @endif
                            @if ($sessionName)
                                Sesi / Gelombang: <strong>{{ $sessionName }}</strong><br>
                            @endif
                        </div>
                    </div>
                @else
                    <p style="font-size: 14px; line-height: 1.6; color: #475569; margin: 0 0 20px 0;">
                        Berkas pendaftaran peserta untuk event <strong>{{ $eventName }}</strong> memerlukan perbaikan sebelum Digital Pass dapat diterbitkan.
                    </p>
                    <div style="background-color: #FFF1F2; border: 1px solid #FECDD3; border-radius: 12px; padding: 20px; margin-bottom: 24px;">
                        <div style="font-size: 12px; font-weight: 700; text-transform: uppercase; color: #9F1239; margin-bottom: 6px;">Catatan Panitia Screening</div>
                        <div style="font-size: 14px; color: #881337; line-height: 1.6;">
                            {{ $notes ?: 'Mohon periksa kembali kelengkapan dan kejelasan berkas yang diunggah.' }}
                        </div>
                    </div>
                @endif

                <table width="100%" cellpadding="0" cellspacing="0">
                    <tr>
                        <td align="center">
                            <a href="{{ $portalUrl }}" style="display: inline-block; background: linear-gradient(135deg, #EA580C, #DC2626); color: #FFFFFF; font-size: 14px; font-weight: 700; text-decoration: none; padding: 12px 28px; border-radius: 10px;">
                                {{ $isPassed ? 'Lihat & Unduh Digital Pass' : 'Perbarui Berkas di Portal' }} &rarr;
                            </a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
