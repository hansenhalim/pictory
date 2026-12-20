<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Pictory Photobooth · Still developing</title>
        <meta name="description" content="Pictory Photobooth: a DSLR booth that prints every guest a keepsake and gives hosts an album of the whole night. Our new site is still developing.">
        <link rel="canonical" href="{{ url('/') }}">

        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Pictory">
        <meta property="og:title" content="Pictory Photobooth">
        <meta property="og:description" content="We help preserve the moment. Our new site is still developing.">
        <meta property="og:url" content="{{ url('/') }}">
        <meta property="og:image" content="{{ asset('images/moment-cover.jpg') }}">
        <meta property="og:image:type" content="image/jpeg">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="Pictory Photobooth">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:image" content="{{ asset('images/moment-cover.jpg') }}">
        <meta name="theme-color" content="#080808">
        <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

        @fonts(['bodoni-moda', 'manrope'])
        @vite(['resources/css/welcome.css'])
    </head>
    <body>
        <div class="welcome-grain"></div>

        <header class="welcome-nav">
            <a href="{{ url('/') }}">
                <img src="{{ asset('images/pictory-logo.svg') }}" alt="Pictory Photobooth" width="118" height="75">
            </a>
            <div class="welcome-nav-center">Pictory Photobooth · We help preserve the moment</div>
            <div class="welcome-nav-end">
                <span class="welcome-safelight" aria-hidden="true"></span>
                Under construction
            </div>
        </header>

        <main>
            <section class="welcome-hero">
                <div>
                    <p class="welcome-eyebrow">A new site, in the darkroom</p>
                    <h1>Something good is <em>still developing.</em></h1>
                    <p class="welcome-lede">
                        We're putting the finishing touches on our new home. Until it comes out of the tray,
                        you'll find us where we belong: in the room, keeping the night.
                    </p>
                </div>

                <div class="welcome-strip" aria-hidden="true">
                    <div class="welcome-frame"></div>
                    <div class="welcome-frame"></div>
                    <div class="welcome-frame"></div>
                    <div class="welcome-strip-caption">pictory</div>
                </div>
            </section>

            <section class="welcome-services">
                <div class="welcome-services-head">
                    <span>WHAT WE DO</span>
                    <span>WHILE YOU WAIT</span>
                </div>

                <div class="welcome-services-grid">
                    <article class="welcome-service">
                        <div class="welcome-service-number">01</div>
                        <h2>The booth</h2>
                        <p>A DSLR photobooth that shoots, frames and prints in seconds, styled to your event.</p>
                    </article>
                    <article class="welcome-service">
                        <div class="welcome-service-number">02</div>
                        <h2>The print</h2>
                        <p>Every guest walks away with a paper in hand, and a QR code to its soft copy.</p>
                    </article>
                    <article class="welcome-service">
                        <div class="welcome-service-number">03</div>
                        <h2>The moment</h2>
                        <p>Hosts get a private album of the whole night, with the notes guests left behind.</p>
                    </article>
                </div>
            </section>

            <section class="welcome-closing">
                <span>THE NIGHT ENDS.</span>
                <strong>The pictures <em>don't.</em></strong>
            </section>
        </main>

        <footer class="welcome-footer">PICTORY PHOTOBOOTH · © {{ now()->year }} · WE HELP PRESERVE THE MOMENT</footer>
    </body>
</html>
