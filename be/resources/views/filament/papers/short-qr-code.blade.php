@php
    /**
     * The QR code printed on a paper, its short code and the link it opens.
     *
     * @var \App\Models\ShortCode $shortCode
     */
@endphp

<div style="display: flex; flex-direction: column; align-items: center; gap: 0.75rem; text-align: center;">
    <div style="width: 16rem; max-width: 100%; border-radius: 0.5rem; overflow: hidden; line-height: 0;">
        {!! $shortCode->qrCodeSvg() !!}
    </div>
    <p style="font-family: ui-monospace, monospace; font-size: 1.5rem; font-weight: 600; letter-spacing: 0.2em;">
        {{ $shortCode->code }}
    </p>
    <p class="fi-in-placeholder" style="word-break: break-all;">
        {{ $shortCode->qrCodeUrl() }}
    </p>
</div>
