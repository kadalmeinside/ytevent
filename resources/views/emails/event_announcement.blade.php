<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $emailSubject }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #F8FAFC; margin: 0; padding: 10px 6px; color: #0F172A;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 680px; width: 100%; margin: 0 auto; background-color: #FFFFFF; border-radius: 14px; border: 1px solid #E2E8F0; overflow: hidden;">
        <tr>
            <td style="background: linear-gradient(135deg, #EA580C, #DC2626); padding: 20px 18px; color: #FFFFFF;">
                <div style="font-size: 19px; font-weight: 800;">YTEvent Football</div>
                <div style="font-size: 12px; opacity: 0.92; margin-top: 2px;">Informasi Resmi &amp; Regulasi: {{ $event->name }}</div>
            </td>
        </tr>
        <tr>
            <td style="padding: 20px 18px;">
                <h1 style="font-size: 18px; font-weight: 700; color: #0F172A; margin: 0 0 12px 0;">
                    Halo{{ $recipientName ? ', ' . $recipientName : '' }}!
                </h1>

                @if (! empty($participantNames))
                    <p style="font-size: 13px; line-height: 1.6; color: #334155; margin: 0 0 16px 0;">
                        Informasi ini ditujukan untuk peserta / tim terdaftar Anda pada event <strong>{{ $event->name }}</strong>:
                        <strong>{{ implode(', ', $participantNames) }}</strong>.
                    </p>
                @endif

                <!-- Ringkasan Jadwal & Lokasi -->
                <div style="background-color: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 14px; margin-bottom: 18px;">
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #64748B; margin-bottom: 8px;">
                        Jadwal &amp; Lokasi Pelaksanaan
                    </div>
                    <div style="font-size: 13px; color: #0F172A; line-height: 1.6;">
                        Event: <strong>{{ $event->name }}</strong> ({{ $event->age_category }})<br>
                        Lokasi: <strong>{{ $event->venue_name }}</strong> ({{ $event->city }})<br>
                        @if ($event->match_start_date)
                            Tanggal: <strong>{{ $event->match_start_date->format('d M Y') }}@if ($event->match_end_date && $event->match_end_date->ne($event->match_start_date)) s/d {{ $event->match_end_date->format('d M Y') }}@endif</strong><br>
                        @endif
                        @if ($event->venue_maps_url)
                            Peta Lokasi: <a href="{{ $event->venue_maps_url }}" style="color: #EA580C; font-weight: 600; text-decoration: underline;">Buka Google Maps</a>
                        @endif
                    </div>
                </div>

                @if (! empty($additionalInfo))
                    <div style="margin-bottom: 20px;">
                        <div style="font-size: 13px; font-weight: 700; color: #0F172A; margin-bottom: 8px;">
                            Informasi Penting Pendaftaran &amp; Pelaksanaan
                        </div>
                        <div style="font-size: 14px; line-height: 1.65; color: #334155; white-space: pre-line;">{{ $additionalInfo }}</div>
                    </div>
                @endif

                @if (! empty($checklistItems))
                    <div style="background-color: #FFF7ED; border: 1px solid #FED7AA; border-radius: 10px; padding: 14px; margin-bottom: 20px;">
                        <div style="font-size: 13px; font-weight: 700; color: #9A3412; margin-bottom: 8px;">
                            Perlengkapan &amp; Berkas yang Wajib Dibawa
                        </div>
                        <ul style="margin: 0; padding-left: 18px; font-size: 13px; line-height: 1.7; color: #7C2D12;">
                            @foreach ($checklistItems as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom: 20px;">
                    <tr>
                        <td align="center">
                            <a href="{{ $portalUrl }}" style="display: inline-block; background: linear-gradient(135deg, #EA580C, #DC2626); color: #FFFFFF; font-size: 14px; font-weight: 700; text-decoration: none; padding: 12px 24px; border-radius: 10px; margin: 4px;">
                                Buka Portal Peserta &rarr;
                            </a>
                            @if ($regulationUrl)
                                <a href="{{ $regulationUrl }}" style="display: inline-block; background-color: #0F172A; color: #FFFFFF; font-size: 14px; font-weight: 700; text-decoration: none; padding: 12px 24px; border-radius: 10px; margin: 4px;">
                                    Unduh PDF Regulasi
                                </a>
                            @endif
                        </td>
                    </tr>
                </table>

                @if ($event->contact_person || $event->contact_whatsapp)
                    <div style="border-top: 1px solid #E2E8F0; padding-top: 16px; font-size: 12px; color: #64748B; line-height: 1.6;">
                        Butuh bantuan? Hubungi Panitia Resmi:
                        <strong>{{ $event->contact_person ?: 'Panitia Event' }}</strong>
                        @if ($event->contact_whatsapp)
                            (WhatsApp: <strong>{{ $event->contact_whatsapp }}</strong>)
                        @endif
                    </div>
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
