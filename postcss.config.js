// postcss.config.js
module.exports = {
  plugins: [
    require('postcss-prefix-selector')({
      prefix: '.atria-connector-app',
    }),
    require('tailwindcss'),
    require('autoprefixer'),
  ]
}
