<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PlayIcon from '@/Components/PlayIcon.vue';
import { barsPath } from '@/lib/waveform';

defineProps({
    canRegister: { type: Boolean, default: false },
});

// Made-up channels, drawn from a few numbers each: `beat` is how many hits
// there are, `hold` how long they ring (1 is a steady wash), `rests` where the
// player sits out.
const wave = ({ beat, hold, seed, rests = [] }, count = 110) => barsPath(Array.from({ length: count }, (_, i) => {
    const at = i / count;
    if (rests.some(([from, to]) => at >= from && at < to)) return 0;
    const noise = Math.abs(Math.sin((i + 1) * 12.9898 * seed) * 43758.5453) % 1;
    const decay = Math.exp(-((at * beat) % 1) / hold);
    const swell = 0.75 + 0.25 * Math.sin(at * Math.PI * 2 * seed);
    return 100 * decay * swell * (0.65 + 0.35 * noise);
}));

const show = [
    { name: 'Lead vox', path: wave({ beat: 9, hold: 0.7, seed: 1.3, rests: [[0, 0.1], [0.46, 0.55]] }) },
    { name: 'Guitar', path: wave({ beat: 5, hold: 1.4, seed: 2.1 }) },
    { name: 'Bass', path: wave({ beat: 14, hold: 0.9, seed: 0.7, rests: [[0, 0.05]] }) },
    { name: 'Drums', path: wave({ beat: 22, hold: 0.3, seed: 1.9 }) },
];
const channels = [
    { name: 'Kick', path: wave({ beat: 20, hold: 0.2, seed: 1.1 }) },
    { name: 'Snare', path: wave({ beat: 10, hold: 0.22, seed: 2.7, rests: [[0, 0.06]] }) },
    { name: 'Keys', path: wave({ beat: 4, hold: 1.2, seed: 0.9, rests: [[0.4, 0.52]] }) },
    { name: 'BV Priya', path: wave({ beat: 7, hold: 0.6, seed: 1.7, rests: [[0, 0.22], [0.5, 0.68]] }) },
    { name: 'Room', path: wave({ beat: 2, hold: 3, seed: 2.3 }) },
];
const crowd = [
    { from: 'Sam', what: '6 photos', done: 100 },
    { from: 'Alex', what: '2 videos', done: 100 },
    { from: 'You', what: '3 photos', done: 60 },
];
const set = [
    { name: 'Intro / Walk on', length: '1:34' },
    { name: 'Low Tide', length: '4:31' },
    { name: 'Soft Landing', length: '4:58' },
    { name: 'Copper Wire', length: '4:06' },
];
</script>

<template>
    <Head title="Every show you play, kept in one place" />
    <div class="welcome">
        <div class="night">
            <header class="wrap top">
                <img src="/images/logo-dark.png" alt="Band Bootlegs" />
                <Link v-if="$page.props.auth.user" :href="route('events.index')" class="log-in">Open your events</Link>
                <Link v-else :href="route('login')" class="log-in">Log in</Link>
            </header>
            <section class="wrap hero">
                <div class="pitch">
                    <h1>Every show you play, kept in one place</h1>
                    <p>Upload the multitrack from the desk and the photos from the crowd. Mix it in the browser, then send one link.</p>
                    <Link v-if="canRegister && !$page.props.auth.user" :href="route('register')" class="btn btn-bright cta">Create your band</Link>
                </div>
                <!-- A picture of the app, not controls. -->
                <div class="card" role="img" aria-label="Example: a show called Harbor Hall with 14 songs and a waveform for each channel">
                    <div class="card-head">
                        <div>
                            <div class="card-title">Harbor Hall</div>
                            <div class="card-facts">14 songs, 63 photos and videos</div>
                        </div>
                        <span class="play"><PlayIcon /></span>
                    </div>
                    <div v-for="c in show" :key="c.name" class="channel tall">
                        <span>{{ c.name }}</span>
                        <svg viewBox="0 0 1000 100" preserveAspectRatio="none"><path :d="c.path" /></svg>
                    </div>
                </div>
            </section>
        </div>

        <main class="wrap">
            <section class="point">
                <div class="words">
                    <h2>Mix the show after the show</h2>
                    <p>Upload the .wav files from your mixer. Every channel gets its own level, pan, mute and solo, on a computer or a phone.</p>
                </div>
                <div class="picture night panel" aria-hidden="true">
                    <div v-for="c in channels" :key="c.name" class="channel">
                        <span>{{ c.name }}</span>
                        <svg viewBox="0 0 1000 100" preserveAspectRatio="none"><path :d="c.path" /></svg>
                    </div>
                </div>
            </section>

            <section class="point flip">
                <div class="words">
                    <h2>Get the photos the crowd took</h2>
                    <p>Put a QR code on the merch table. People scan it and add photos and videos from their phones, with no account.</p>
                </div>
                <div class="picture list" aria-hidden="true">
                    <div v-for="c in crowd" :key="c.from" class="upload">
                        <div><strong>{{ c.from }}</strong><span>{{ c.what }}</span></div>
                        <div class="bar"><div :style="{ width: `${c.done}%` }" /></div>
                    </div>
                </div>
            </section>

            <section class="point">
                <div class="words">
                    <h2>Send one link</h2>
                    <p>Fans, venues and the new bass player open the same page: the set in order, the photos, and a play button. You can turn the link off any time.</p>
                </div>
                <div class="picture list" aria-hidden="true">
                    <div v-for="(s, i) in set" :key="s.name" class="song"><span>{{ i + 1 }}</span><strong>{{ s.name }}</strong><span>{{ s.length }}</span></div>
                </div>
            </section>
        </main>

        <footer class="night">
            <div class="wrap closing">
                <p>Start with your last show</p>
                <Link v-if="$page.props.auth.user" :href="route('events.index')" class="btn btn-bright cta">Open your events</Link>
                <Link v-else-if="canRegister" :href="route('register')" class="btn btn-bright cta">Create your band</Link>
            </div>
        </footer>
    </div>
</template>

<style scoped>
.welcome { min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; background: #fff; color: #1e293b; padding-bottom: var(--player-height, 0px); }
.night { background: var(--night); color: #fff; }
.wrap { box-sizing: border-box; width: 100%; max-width: 1200px; margin: 0 auto; padding: 0 32px; }
.top { display: flex; align-items: center; justify-content: space-between; padding-top: 16px; padding-bottom: 16px; }
.top img { display: block; height: 36px; width: auto; }
.log-in { min-height: 52px; display: inline-flex; align-items: center; padding: 0 12px; margin-right: -12px; color: #fff; font-size: 17px; font-weight: 600; }
.cta { height: 52px; padding: 0 24px; font-size: 17px; }

.hero { display: flex; flex-wrap: wrap; align-items: center; gap: 48px 64px; padding-top: 64px; padding-bottom: 88px; }
.pitch { flex: 1 1 460px; min-width: 0; display: flex; flex-direction: column; align-items: flex-start; gap: 22px; }
h1 { margin: 0; font-size: clamp(42px, 5.2vw, 68px); line-height: 1.03; letter-spacing: -0.035em; text-wrap: balance; }
.pitch p { margin: 0; max-width: 500px; font-size: 19px; line-height: 1.55; color: #c4d2cd; }
.card { flex: 1 1 440px; min-width: 0; box-sizing: border-box; padding: 24px; display: flex; flex-direction: column; gap: 16px; background: #17211e; border-radius: 12px; }
.card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
.card-title { font-family: Poppins, Inter, sans-serif; font-size: 24px; font-weight: 700; }
.card-facts { font-size: 15px; color: #c4d2cd; }
.play { flex: none; width: 52px; height: 52px; display: grid; place-items: center; border-radius: 50%; background: var(--bright); color: var(--on-bright); font-size: 20px; }

.channel { display: flex; align-items: center; gap: 14px; }
.channel span { flex: none; width: 76px; font-size: 14px; color: #c4d2cd; }
.channel svg { flex: 1; min-width: 0; height: 34px; }
.channel.tall svg { height: 52px; }
.channel path { stroke: #34d399; stroke-width: 2.5px; vector-effect: non-scaling-stroke; fill: none; }

main.wrap { display: flex; flex-direction: column; gap: 88px; padding-top: 88px; padding-bottom: 88px; }
.point { display: flex; flex-wrap: wrap; align-items: center; gap: 32px 72px; }
.flip { flex-direction: row-reverse; }
.words { flex: 1 1 340px; min-width: 0; }
h2 { margin: 0; font-size: 34px; line-height: 1.15; font-weight: 700; letter-spacing: -0.02em; text-wrap: balance; }
.words p { margin: 14px 0 0; max-width: 460px; font-size: 18px; line-height: 1.55; color: #475569; }
.picture { flex: 1 1 420px; min-width: 0; box-sizing: border-box; border-radius: 12px; }
.panel { padding: 28px; display: flex; flex-direction: column; gap: 14px; }
.list { border: 1px solid #cbd5e1; overflow: hidden; font-size: 17px; }
.list > div { padding: 16px 20px; border-bottom: 1px solid #e8edf3; }
.list > div:last-child { border-bottom: 0; }
.list strong { font-weight: 500; }
.list span { color: #526077; }
.song { display: flex; gap: 16px; }
.song strong { flex: 1; }
.song span:first-child { width: 16px; }
.upload > div:first-child { display: flex; justify-content: space-between; }
.bar { height: 6px; margin-top: 12px; border-radius: 3px; background: #e2e8f0; overflow: hidden; }
.bar div { height: 100%; background: var(--p-primary-color); }

footer { margin-top: auto; }
.closing { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 20px; padding-top: 40px; padding-bottom: 40px; }
.closing p { margin: 0; font-family: Poppins, Inter, sans-serif; font-size: 28px; font-weight: 700; letter-spacing: -0.02em; }

@media (max-width: 640px) {
    .wrap { padding-left: 20px; padding-right: 20px; }
    .top { padding-top: 8px; padding-bottom: 8px; }
    .top img { height: 30px; }
    .hero { padding-top: 32px; padding-bottom: 48px; }
    .pitch, .card, .words, .picture { flex-basis: 100%; }
    .pitch .cta { width: 100%; }
    .card { padding: 20px; }
    main.wrap { gap: 56px; padding-top: 56px; padding-bottom: 56px; }
    h2 { font-size: 28px; }
    .panel { padding: 20px; }
    .channel path { stroke-width: 1.25px; }
}
@media (hover: hover) {
    .log-in:hover { color: #6ee7b7; }
}
</style>
