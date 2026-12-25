import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';
import animate from 'tailwindcss-animate';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.jsx',
        './resources/js/**/*.tsx',
        './resources/js/**/*.ts',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],
                bn: ['"Hind Siliguri"', '"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                en: ['"Plus Jakarta Sans"', '"Hind Siliguri"', 'system-ui', 'sans-serif'],
                mono: ['"IBM Plex Mono"', 'ui-monospace', 'SFMono-Regular', 'monospace'],
            },
            opacity: {2:'0.02',3:'0.03',4:'0.04',5:'0.05',6:'0.06',8:'0.08',10:'0.1',12:'0.12',14:'0.14',15:'0.15',16:'0.16',18:'0.18',20:'0.2',22:'0.22',25:'0.25',30:'0.3',35:'0.35',40:'0.4',45:'0.45',50:'0.5',55:'0.55',60:'0.6',65:'0.65',70:'0.7',75:'0.75',80:'0.8',85:'0.85',90:'0.9',92:'0.92',95:'0.95'},
            spacing: {'4.5':'1.125rem','5.5':'1.375rem','6.5':'1.625rem','7.5':'1.875rem','8.5':'2.125rem','9.5':'2.375rem','10.5':'2.625rem','11.5':'2.875rem','12.5':'3.125rem','13':'3.25rem','15':'3.75rem','17':'4.25rem','18':'4.5rem','19':'4.75rem','21':'5.25rem','22':'5.5rem'},
            colors: {
                plum: {950:'#1C0823',900:'#2A0D35',800:'#411550',700:'#571D6B',600:'#6F2A87',200:'#E5D7EE',100:'#F4EEF8',50:'#FAF7FC'},
                mint: {700:'#0B6E4B',600:'#0F8A5F',100:'#E5F6EE'},
                background: 'hsl(var(--background) / <alpha-value>)',
                foreground: 'hsl(var(--foreground) / <alpha-value>)',
                card: {
                    DEFAULT: 'hsl(var(--card) / <alpha-value>)',
                    foreground: 'hsl(var(--card-foreground) / <alpha-value>)',
                },
                popover: {
                    DEFAULT: 'hsl(var(--popover) / <alpha-value>)',
                    foreground: 'hsl(var(--popover-foreground) / <alpha-value>)',
                },
                primary: {
                    DEFAULT: 'hsl(var(--primary) / <alpha-value>)',
                    foreground: 'hsl(var(--primary-foreground) / <alpha-value>)',
                },
                secondary: {
                    DEFAULT: 'hsl(var(--secondary) / <alpha-value>)',
                    foreground: 'hsl(var(--secondary-foreground) / <alpha-value>)',
                },
                muted: {
                    DEFAULT: 'hsl(var(--muted) / <alpha-value>)',
                    foreground: 'hsl(var(--muted-foreground) / <alpha-value>)',
                },
                accent: {
                    DEFAULT: 'hsl(var(--accent) / <alpha-value>)',
                    foreground: 'hsl(var(--accent-foreground) / <alpha-value>)',
                },
                destructive: {
                    DEFAULT: 'hsl(var(--destructive) / <alpha-value>)',
                    foreground: 'hsl(var(--destructive-foreground) / <alpha-value>)',
                },
                border: 'hsl(var(--border) / <alpha-value>)',
                input: 'hsl(var(--input) / <alpha-value>)',
                ring: 'hsl(var(--ring) / <alpha-value>)',
            },
        },
    },

    plugins: [forms, animate],
};
