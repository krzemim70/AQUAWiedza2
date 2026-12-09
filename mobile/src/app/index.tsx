import { Redirect } from 'expo-router';

import { useSession } from '@/state/session';

export default function IndexScreen() {
  const { state } = useSession();

  if (state.status === 'authenticated' || state.status === 'guest') {
    return <Redirect href="/(tabs)/pulpit" />;
  }

  if (state.status === 'consents_required') {
    return <Redirect href="/(auth)/consents" />;
  }

  return <Redirect href="/(auth)/login" />;
}
