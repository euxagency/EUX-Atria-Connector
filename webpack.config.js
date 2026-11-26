const path = require('path');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');

module.exports = {
    entry: {
        'atria-connector-admin-app': './src/admin/atria-connector-admin-app.js',
    },
    output: {
        filename: '[name].js',
        path: path.resolve(__dirname, 'admin/js'),
    },
    module: {
        rules: [
            {
                test: /\.(js|jsx)$/,
                exclude: /node_modules/,
                use: {
                    loader: 'babel-loader',
                    options: {
                        presets: ['@babel/preset-env', '@babel/preset-react']
                    }
                }
            },
            {
                // DataViews styles.
                test: /\.css$/,
                include: /node_modules[\\/]@wordpress[\\/]dataviews/,
                use: [
                    MiniCssExtractPlugin.loader,
                    'css-loader',
                ],
            },
            {
                test: /\.css$/,
                exclude: /node_modules/,
                use: [
                    MiniCssExtractPlugin.loader,
                    'css-loader',
                    'postcss-loader'
                ],
            },
        ],
    },
    plugins: [
        new MiniCssExtractPlugin({
            filename: '../css/[name].css',
        }),
    ],
    externals: {
        '@wordpress/element':    'wp.element',
        '@wordpress/components': 'wp.components',
        '@wordpress/i18n':       'wp.i18n',
        '@wordpress/api-fetch':  'wp.apiFetch',
        'react':                 'React',
        'react-dom':             'ReactDOM',
    }
};
