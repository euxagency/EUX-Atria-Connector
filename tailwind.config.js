/** @type {import('tailwindcss').Config} */

// Tailwind type and text colours read the shared tokens in admin/css/atria-connector-admin.css.
const token = (name) => `var(--atria-connector-${name})`;

module.exports = {
    content: [
      "./src/**/*.{js,jsx,ts,tsx,html}",
    ],
    theme: {
      extend: {
        fontSize: {
          '2xs': token('text-2xs'),
          xs: token('text-xs'),
          sm: token('text-sm'),
          base: token('text-base'),
          md: token('text-md'),
          lg: token('text-lg'),
          xl: token('text-xl'),
          '2xl': token('text-2xl'),
          '3xl': token('text-3xl'),
        },
        fontWeight: {
          light: token('weight-light'),
          normal: token('weight-regular'),
          medium: token('weight-medium'),
          semibold: token('weight-semibold'),
        },
        colors: {
          ink: token('ink'),
          muted: token('muted'),
          good: token('good'),
          bad: token('bad'),
        },
      },
    },
    plugins: [],
  }
