import { definePreset } from '@primeuix/themes';
import Aura from '@primeuix/themes/aura';

// The app's one accent, set here so every PrimeVue component picks it up. White
// text and links need the dark green; the bright one (--bright in app.css) is
// only for buttons on the near-black areas, with dark text on it.
export default definePreset(Aura, {
    semantic: {
        primary: Object.fromEntries(
            [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950].map((step) => [step, `{emerald.${step}}`]),
        ),
        formField: { borderRadius: '8px' },
        focusRing: { width: '2px', style: 'solid', color: '{emerald.500}', offset: '2px' },
        colorScheme: {
            light: {
                primary: {
                    color: '{emerald.700}',
                    contrastColor: '#ffffff',
                    hoverColor: '{emerald.800}',
                    activeColor: '{emerald.900}',
                },
                highlight: { background: '#e8f7f1', focusBackground: '#d5f0e4', color: '#065f46', focusColor: '#065f46' },
                text: { color: '#1e293b', hoverColor: '#0f172a', mutedColor: '#526077', hoverMutedColor: '#3f4c61' },
            },
        },
    },
});
