const { withAndroidManifest } = require('@expo/config-plugins');

module.exports = ({ config }) => {
  if (process.env.EXPO_PUBLIC_TEST_HTTP !== '1') return config;

  return withAndroidManifest(config, (result) => {
    result.modResults.manifest.application[0].$['android:usesCleartextTraffic'] = 'true';
    return result;
  });
};
