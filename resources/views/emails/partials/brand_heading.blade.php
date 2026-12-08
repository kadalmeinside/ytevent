<div style="font-size: 20px; font-weight: 800; letter-spacing: -0.5px;">{{ $appName ?? \App\Models\SystemSetting::appName() }}</div>
@if(!empty($appTagline ?? \App\Models\SystemSetting::appTagline()))
    <div style="font-size: 12px; opacity: 0.92; margin-top: 2px;">{{ $appTagline ?? \App\Models\SystemSetting::appTagline() }}</div>
@endif
@if(!empty($subtitle))
    <div style="font-size: 11px; opacity: 0.88; margin-top: 6px; padding-top: 6px; border-top: 1px solid rgba(255, 255, 255, 0.25);">{{ $subtitle }}</div>
@endif
