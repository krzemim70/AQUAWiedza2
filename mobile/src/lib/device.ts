import * as Device from 'expo-device';
import { Platform } from 'react-native';

export function getDeviceName(): string {
  const candidates = [
    Device.deviceName,
    Device.modelName,
    [Device.brand, Device.osName].filter(Boolean).join(' '),
    Platform.OS === 'ios' ? 'iPhone' : Platform.OS === 'android' ? 'Android' : 'Urządzenie mobilne',
  ];

  for (const candidate of candidates) {
    if (typeof candidate === 'string') {
      const cleaned = candidate.trim().slice(0, 100).trim();
      if (cleaned.length >= 2) {
        return cleaned;
      }
    }
  }

  return 'Urządzenie mobilne';
}
