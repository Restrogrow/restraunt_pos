import AsyncStorage from '@react-native-async-storage/async-storage';
import { Ionicons } from '@expo/vector-icons';
import { NavigationContainer } from '@react-navigation/native';
import { createBottomTabNavigator } from '@react-navigation/bottom-tabs';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { StatusBar } from 'expo-status-bar';
import { Component, useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, AppState, BackHandler, Dimensions, Platform, Pressable, StyleSheet, Text, View, useWindowDimensions } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import * as ScreenOrientation from 'expo-screen-orientation';
import {
  useFonts,
  Poppins_400Regular,
  Poppins_500Medium,
  Poppins_600SemiBold,
  Poppins_700Bold,
} from '@expo-google-fonts/poppins';
import * as SplashScreen from 'expo-splash-screen';

import { AuthProvider, useAuth } from './context/AuthContext';
import DemoDeepLink from './demo/DemoDeepLink';
import RidersScreen from './screens/RidersScreen';
import TabBar from './components/TabBar';
import OrderAlertWatcher from './components/OrderAlertWatcher';
import OrderWatchBridge from './components/OrderWatchBridge';
import WebAudioUnlockBanner from './components/WebAudioUnlockBanner';
import ConnectionBanner from './components/ConnectionBanner';
import LiveFeed from './components/LiveFeed';
import { FeedbackHost } from './components/ui/Feedback';
import { CONTENT_MAX } from './hooks/useLayout';
import { getBiometricLockEnabled } from './config/biometricSettings';
import { navigationRef } from './navigationRef';
import { colors, font } from './theme';
import { authenticate, isBiometricSupported } from './utils/biometricAuth';
import { keepPrinterConnected, stopKeepingPrinterConnected } from './utils/bluetoothPrinter';
import { getPrinterSettings } from './config/printerSettings';
import LoginScreen from './screens/LoginScreen';
import WelcomeScreen from './screens/WelcomeScreen';
import { DEMO } from './config/api';
import HomeScreen from './screens/HomeScreen';
import OrdersScreen from './screens/OrdersScreen';
import OrderDetailScreen from './screens/OrderDetailScreen';
import POSScreen from './screens/POSScreen';
import MenuScreen from './screens/MenuScreen';
import MenuItemScreen from './screens/MenuItemScreen';
import MoreScreen from './screens/MoreScreen';
import KitchenScreen from './screens/KitchenScreen';
import TablesScreen from './screens/TablesScreen';
import WaiterCallsScreen from './screens/WaiterCallsScreen';
import ReservationsScreen from './screens/ReservationsScreen';
import RoomsScreen from './screens/RoomsScreen';
import CustomersScreen from './screens/CustomersScreen';
import ReportsScreen from './screens/ReportsScreen';
import LoyaltyScreen from './screens/LoyaltyScreen';
import SettingsScreen, { SettingsSectionScreen } from './screens/SettingsScreen';
import LogsScreen from './screens/LogsScreen';
import ShiftHomeScreen from './screens/ShiftHomeScreen';
import RiderHomeScreen from './screens/RiderHomeScreen';

import { useAccess, withAccess } from './utils/access';
import { makesTickets, staffRole } from './utils/roles';

// sections Super Admin can switch off (utils/access.js): a locked page instead of the screen
const Gated = {
  POS: withAccess(POSScreen, 'POS'),
  Kitchen: withAccess(KitchenScreen, 'Kitchen'),
  Tables: withAccess(TablesScreen, 'Tables'),
  WaiterCalls: withAccess(WaiterCallsScreen, 'WaiterCalls'),
  Reservations: withAccess(ReservationsScreen, 'Reservations'),
  Rooms: withAccess(RoomsScreen, 'Rooms'),
  Customers: withAccess(CustomersScreen, 'Customers'),
  Reports: withAccess(ReportsScreen, 'Reports'),
  Loyalty: withAccess(LoyaltyScreen, 'Loyalty'),
  Riders: withAccess(RidersScreen, 'Riders'),
};

SplashScreen.preventAutoHideAsync().catch(() => {});

// A render error anywhere below this (a bad API response shaped
// unexpectedly, a null field the UI didn't guard for, ...) used to take the
// whole app down to a blank/crashed screen with no way back short of force-
// closing and reopening. Error boundaries only catch render-time errors —
// not the try/catch'd async ones already handled per-screen — so this is
// specifically the "something I didn't anticipate" safety net.
class ErrorBoundary extends Component {
  state = { error: null };

  static getDerivedStateFromError(error) {
    return { error };
  }

  render() {
    if (this.state.error) {
      return (
        <View style={crashStyles.wrap}>
          <View style={crashStyles.iconWrap}>
            <Ionicons name="alert-circle-outline" size={34} color={colors.danger} />
          </View>
          <Text style={crashStyles.title}>Something went wrong</Text>
          <Text style={crashStyles.subtitle}>
            The app hit an unexpected problem. Tap below to try again — if it keeps happening, let support know.
          </Text>
          <Pressable
            style={({ pressed }) => [crashStyles.button, pressed && { opacity: 0.9 }]}
            onPress={() => this.setState({ error: null })}
          >
            <Ionicons name="refresh" size={16} color="#fff" />
            <Text style={crashStyles.buttonText}>Try Again</Text>
          </Pressable>
        </View>
      );
    }
    return this.props.children;
  }
}

const crashStyles = StyleSheet.create({
  wrap: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.bg,
    paddingHorizontal: 40,
  },
  iconWrap: {
    width: 76,
    height: 76,
    borderRadius: 38,
    backgroundColor: colors.dangerBg,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 20,
  },
  title: {
    fontFamily: font.semiBold,
    fontSize: 17,
    color: colors.ink,
    marginBottom: 6,
  },
  subtitle: {
    fontFamily: font.regular,
    fontSize: 13,
    color: colors.inkSoft,
    textAlign: 'center',
    marginBottom: 26,
    lineHeight: 19,
  },
  button: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: colors.primary,
    borderRadius: 999,
    paddingHorizontal: 28,
    paddingVertical: 13,
  },
  buttonText: {
    color: '#fff',
    fontFamily: font.semiBold,
    fontSize: 14,
  },
});

const APP_NAME = 'Restrogrow Partner';

// Deliberately NOT persisting react-navigation's state anymore. Saving the
// stack meant an auto-opened OrderDetail (new-order alert) got saved as the
// active route — so every subsequent app launch reopened that same order
// detail screen before anything else, even long after it was handled.
// Cold start now always lands on the Orders tab, which is what counter
// staff expect.

// Wide screens (a desktop browser, a big tablet in landscape) get the app as a centred
// column (CONTENT_MAX) instead of stretching cards, grids and the floating bars edge to
// edge. Phones are untouched — they're always narrower than the cap.
function WebFrame({ children }) {
  const { width } = useWindowDimensions();
  if (width <= CONTENT_MAX) {
    return children;
  }
  return (
    <View style={webFrameStyles.outer}>
      <View style={webFrameStyles.frame}>{children}</View>
    </View>
  );
}

const webFrameStyles = StyleSheet.create({
  outer: {
    flex: 1,
    alignItems: 'center',
    backgroundColor: '#12111A',
  },
  frame: {
    flex: 1,
    width: '100%',
    maxWidth: CONTENT_MAX,
    overflow: 'hidden',
    ...Platform.select({ web: { boxShadow: '0 0 40px rgba(0,0,0,0.35)' }, default: {} }),
  },
});

// Phones stay upright (the layouts are built for portrait); tablets may rotate freely.
function useOrientationPolicy() {
  useEffect(() => {
    if (Platform.OS === 'web') return;
    const { width, height } = Dimensions.get('screen');
    const tablet = Math.min(width, height) >= 600;
    (tablet
      ? ScreenOrientation.unlockAsync()
      : ScreenOrientation.lockAsync(ScreenOrientation.OrientationLock.PORTRAIT_UP)
    ).catch(() => {});
  }, []);
}

const Tab = createBottomTabNavigator();
const OrdersStackNav = createNativeStackNavigator();
const MenuStackNav = createNativeStackNavigator();
const MoreStackNav = createNativeStackNavigator();

// Pushed screens slide in from the side, like any native app.
const stackOptions = { headerShown: false, animation: 'slide_from_right', contentStyle: { backgroundColor: colors.bg } };

// Orders tab is its own stack so tapping an order card can push a detail
// screen (with a real back button/gesture) instead of the tab just
// re-rendering in place.
function OrdersStack() {
  return (
    <OrdersStackNav.Navigator screenOptions={stackOptions}>
      <OrdersStackNav.Screen name="OrdersList" component={OrdersScreen} />
      <OrdersStackNav.Screen name="OrderDetail" component={OrderDetailScreen} />
    </OrdersStackNav.Navigator>
  );
}

// Same idea for Menu — tapping an item pushes a detail/edit screen, and the
// header "+" pushes the same screen in create mode.
function MenuStack() {
  return (
    <MenuStackNav.Navigator screenOptions={stackOptions}>
      <MenuStackNav.Screen name="MenuList" component={MenuScreen} />
      <MenuStackNav.Screen name="MenuItem" component={MenuItemScreen} />
    </MenuStackNav.Navigator>
  );
}

// ── One app, every role ────────────────────────────────────────────────────────────────────────
// The staff app was a second build of this one — the same twenty screens, five of them byte for
// byte identical, with its own package name, its own Play listing and its own release to remember.
// The only thing it really added was knowing who had logged in, and that now lives in
// utils/roles.js. One app serves the owner and every member of their team.
//
// Which screens a role gets, as bottom tabs and inside More. A screen that role's login cannot use
// — the server would refuse it anyway — is not shown at all, rather than opening onto an error.
const LAYOUT = {
  manager:   { tabs: ['Home', 'Orders', 'POS', 'Menu', 'More'],
               more: ['Kitchen', 'Tables', 'WaiterCalls', 'Reservations', 'Rooms', 'Customers', 'Riders', 'Reports', 'Loyalty', 'Logs'] },
  waiter:    { tabs: ['Home', 'Tables', 'POS', 'Orders', 'More'],
               more: ['Kitchen', 'WaiterCalls', 'Reservations', 'Customers'] },
  chef:      { tabs: ['Home', 'Kitchen', 'Orders', 'More'], more: ['Tables'] },
  bartender: { tabs: ['Home', 'Kitchen', 'Orders', 'More'], more: ['Tables'] },
  cashier:   { tabs: ['Home', 'Orders', 'POS', 'Tables', 'More'],
               more: ['Kitchen', 'WaiterCalls', 'Reservations', 'Customers', 'Riders'] },
  rider:     { tabs: ['Home', 'More'], more: [] },
};

// Home is the one tab whose screen differs by role: the manager's is the sales dashboard, a rider's
// is their run sheet, everyone else's is their shift.
const HOME_FOR = {
  manager: HomeScreen,
  rider: RiderHomeScreen,
  waiter: ShiftHomeScreen,
  chef: ShiftHomeScreen,
  bartender: ShiftHomeScreen,
  cashier: ShiftHomeScreen,
};

const TABS = {
  Orders: OrdersStack,
  Menu: MenuStack,
  POS: Gated.POS,
  Tables: Gated.Tables,
  Kitchen: Gated.Kitchen,
};

const MORE_SCREENS = {
  Kitchen: Gated.Kitchen,
  Tables: Gated.Tables,
  WaiterCalls: Gated.WaiterCalls,
  Reservations: Gated.Reservations,
  Rooms: Gated.Rooms,
  Customers: Gated.Customers,
  Reports: Gated.Reports,
  Loyalty: Gated.Loyalty,
  Riders: Gated.Riders,
  Logs: LogsScreen,
};

// "More": everything beyond the everyday tabs, one tap from a tidy grid.
function MoreStack({ route }) {
  const pages = (LAYOUT[route?.params?.role] || LAYOUT.manager).more;
  return (
    <MoreStackNav.Navigator screenOptions={stackOptions}>
      <MoreStackNav.Screen name="MoreHome" component={MoreScreen} />
      {pages.map((name) => (
        <MoreStackNav.Screen key={name} name={name} component={MORE_SCREENS[name]} />
      ))}
      {/* Settings is registered for every role — staff need the printer, the alert sounds and
          their own password. It hides the restaurant's own settings from them itself. */}
      <MoreStackNav.Screen name="Settings" component={SettingsScreen} />
      <MoreStackNav.Screen name="SettingsSection" component={SettingsSectionScreen} />
    </MoreStackNav.Navigator>
  );
}

// Re-checks the fingerprint/Face ID gate whenever the authenticated area
// first mounts (covers the common case where the session cookie is still
// valid and the app would otherwise walk straight back in) and again every
// time the app returns to the foreground from background/inactive — so
// "reopening the app" is exactly when it re-locks, not just cold start.
function useAppLock(active) {
  const [locked, setLocked] = useState(false);
  const [checking, setChecking] = useState(true);
  const [retrying, setRetrying] = useState(false);
  const appState = useRef(AppState.currentState);
  // The fingerprint/Face ID/PIN prompt itself moves the app out of 'active' (Face ID: inactive;
  // Android's PIN fallback: background) — its own return must not start another prompt.
  const authInProgress = useRef(false);

  const runAuth = useCallback(async () => {
    authInProgress.current = true;
    try {
      return await authenticate();
    } catch (e) {
      return false;
    } finally {
      authInProgress.current = false;
    }
  }, []);

  const runLock = useCallback(async () => {
    if (authInProgress.current) return;
    const on = await getBiometricLockEnabled();
    const supported = on && (await isBiometricSupported());
    if (!supported) {
      setLocked(false);
      setChecking(false);
      return;
    }
    setChecking(false);
    setLocked(true);
    const ok = await runAuth();
    setLocked(!ok);
  }, [runAuth]);

  // Only starts once there's an actual session to protect — otherwise a
  // fresh install would get a pointless fingerprint prompt before the
  // person has even logged in once.
  useEffect(() => {
    if (!active) return;
    runLock();
  }, [active, runLock]);

  useEffect(() => {
    if (!active) return;
    const sub = AppState.addEventListener('change', (next) => {
      // only a real trip to the background re-locks: 'inactive' alone is the Face ID prompt,
      // Control Center or an incoming-call banner, not leaving the app
      const wasBackground = appState.current === 'background';
      appState.current = next;
      if (wasBackground && next === 'active' && !authInProgress.current) {
        runLock();
      }
    });
    return () => sub.remove();
  }, [active, runLock]);

  const retry = useCallback(async () => {
    setRetrying(true);
    const ok = await runAuth();
    setLocked(!ok);
    setRetrying(false);
  }, [runAuth]);

  return { locked, checking, retry, retrying };
}

function LockScreen({ onRetry, retrying }) {
  // drawn over the app, so the back button must not reach the screens underneath
  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => true);
    return () => sub.remove();
  }, []);
  return (
    <View style={[StyleSheet.absoluteFill, lockStyles.wrap]}>
      <View style={lockStyles.iconWrap}>
        <Ionicons name="finger-print" size={34} color={colors.primary} />
      </View>
      <Text style={lockStyles.title}>App Locked</Text>
      <Text style={lockStyles.subtitle}>Unlock with your fingerprint or Face ID to continue</Text>
      <Pressable style={({ pressed }) => [lockStyles.button, pressed && { opacity: 0.9 }]} onPress={onRetry} disabled={retrying}>
        {retrying ? (
          <ActivityIndicator color="#fff" size="small" />
        ) : (
          <>
            <Ionicons name="lock-open-outline" size={16} color="#fff" />
            <Text style={lockStyles.buttonText}>Try Again</Text>
          </>
        )}
      </Pressable>
    </View>
  );
}

const lockStyles = StyleSheet.create({
  wrap: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.bg,
    paddingHorizontal: 40,
  },
  iconWrap: {
    width: 76,
    height: 76,
    borderRadius: 38,
    backgroundColor: colors.primaryLight,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 20,
  },
  title: {
    fontFamily: font.semiBold,
    fontSize: 17,
    color: colors.ink,
    marginBottom: 6,
  },
  subtitle: {
    fontFamily: font.regular,
    fontSize: 13,
    color: colors.inkSoft,
    textAlign: 'center',
    marginBottom: 26,
    lineHeight: 19,
  },
  button: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: colors.primary,
    borderRadius: 999,
    paddingHorizontal: 28,
    paddingVertical: 13,
  },
  buttonText: {
    color: '#fff',
    fontFamily: font.semiBold,
    fontSize: 14,
  },
});

function RootNavigator() {
  const { user, checkingSession } = useAuth();
  const canSee = useAccess();
  const role = staffRole(user); // owners/branch admins come back as 'manager'
  const { locked, checking: checkingLock, retry, retrying } = useAppLock(!checkingSession && !!user);
  const signedIn = !checkingSession && !!user;
  const [welcomeSeen, setWelcomeSeen] = useState(null);
  useEffect(() => {
    WelcomeScreen.seen().then(setWelcomeSeen);
  }, []);

  // keep the saved Bluetooth printer connected while someone is signed in
  useEffect(() => {
    if (!signedIn) return undefined;
    keepPrinterConnected(async () => {
      const p = await getPrinterSettings();
      return p.type === 'bluetooth' ? p.btAddress : '';
    });
    return stopKeepingPrinterConnected;
  }, [signedIn]);

  if (checkingSession || welcomeSeen === null) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
        <ActivityIndicator size="large" color={colors.primary} />
      </View>
    );
  }

  if (!user) {
    // first launch: the welcome slides, then login (the browser demo goes straight to login)
    if (!welcomeSeen && !DEMO) return <WelcomeScreen onDone={() => setWelcomeSeen(true)} />;
    return <LoginScreen />;
  }

  // Mounted as soon as there's a logged-in user — independent of which tab is open or whether the
  // fingerprint lock screen is up — so what this role must not miss still beeps wherever they are:
  //   chef: new kitchen tickets · bartender: new bar tickets · waiter: online orders, waiter calls,
  //   food ready · manager/cashier: orders and calls. A rider only has their own deliveries.
  return (
    <>
      {/* Both watch website orders coming in, so only the roles that take them get them — a chef,
          a bartender and a rider would just carry a background service and a notification for
          work that isn't theirs. */}
      {!makesTickets(role) && role !== 'rider' ? <OrderAlertWatcher /> : null}
      {!makesTickets(role) && role !== 'rider' ? <OrderWatchBridge /> : null}
      {role !== 'rider' ? <LiveFeed role={role} /> : null}
      {role !== 'rider' ? <WebAudioUnlockBanner /> : null}
      <ConnectionBanner />
      {checkingLock ? (
        <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
          <ActivityIndicator size="large" color={colors.primary} />
        </View>
      ) : (
        // The lock screen covers the tabs instead of replacing them: unmounting the navigator on
        // every return from the background threw away the POS cart (and its open bill), a dish
        // being edited, a photo just picked from the gallery and the open order.
        <View style={{ flex: 1 }}>
          <View
            style={{ flex: 1 }}
            importantForAccessibility={locked ? 'no-hide-descendants' : 'auto'}
            accessibilityElementsHidden={locked}
          >
            <Tab.Navigator
              // remount when the role changes too: the tab list itself is different per role
              key={role + '|' + (user.access_off || []).join(',')}
              tabBar={(props) => <TabBar {...props} />}
              screenOptions={{
                headerShown: false,
                sceneStyle: { backgroundColor: colors.bg },
              }}
            >
              {LAYOUT[role].tabs.filter(canSee).map((name) => (
                <Tab.Screen
                  key={name}
                  name={name}
                  component={name === 'Home' ? HOME_FOR[role] : name === 'More' ? MoreStack : TABS[name]}
                  initialParams={name === 'More' ? { role } : undefined}
                />
              ))}
            </Tab.Navigator>
          </View>
          {locked ? <LockScreen onRetry={retry} retrying={retrying} /> : null}
        </View>
      )}
    </>
  );
}

// RN Web's TextInput renders a real <input>/<textarea>, so on focus the
// browser draws its own default focus ring — a thick black outline in
// Chromium — on top of every text field in the app. There's no RN style
// prop for this (StyleSheet's outlineStyle isn't reliably picked up on
// every input across react-native-web versions), so it's neutralized once
// globally instead of chasing it field-by-field.
function useRemoveWebInputOutline() {
  useEffect(() => {
    if (Platform.OS !== 'web') return;
    const style = document.createElement('style');
    style.textContent = 'input, textarea { outline: none !important; }';
    document.head.appendChild(style);
    return () => style.remove();
  }, []);
}

export default function App() {
  useRemoveWebInputOutline();
  useOrientationPolicy();
  const [fontsLoaded, fontError] = useFonts({
    Poppins_400Regular,
    Poppins_500Medium,
    Poppins_600SemiBold,
    Poppins_700Bold,
  });

  // One-time cleanup of the stale nav-state blob saved by versions that
  // persisted the navigation stack (see comment above APP_NAME). Without
  // this the old JSON just rots in AsyncStorage forever.
  useEffect(() => {
    AsyncStorage.removeItem('navigationState_v1').catch(() => {});
  }, []);

  // The startup logo goes as soon as the fonts are ready. It used to wait for the navigator's onReady,
  // which never fires while the first screen is the welcome or login screen, so on a phone the app
  // stayed on the logo (then a black screen). A font that fails to load no longer blocks the app
  // (the phone's own font is used), and the logo always goes after 6 seconds whatever happens.
  const fontsReady = fontsLoaded || !!fontError;
  useEffect(() => {
    if (fontsReady) SplashScreen.hideAsync().catch(() => {});
  }, [fontsReady]);
  useEffect(() => {
    const t = setTimeout(() => SplashScreen.hideAsync().catch(() => {}), 6000);
    return () => clearTimeout(t);
  }, []);
  const onLayoutRootView = useCallback(() => {
    SplashScreen.hideAsync().catch(() => {});
  }, []);

  if (!fontsReady) {
    return (
      <WebFrame>
        <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
          <ActivityIndicator size="large" color={colors.primary} />
        </View>
      </WebFrame>
    );
  }

  return (
    <WebFrame>
      <SafeAreaProvider>
        <AuthProvider>
          <NavigationContainer
            ref={navigationRef}
            onReady={onLayoutRootView}
            documentTitle={{
              formatter: (options, route) => options?.title ?? route?.name ?? APP_NAME,
            }}
          >
            <StatusBar style="light" />
            <ErrorBoundary>
              <RootNavigator />
            </ErrorBoundary>
            <DemoDeepLink />
            <FeedbackHost />
          </NavigationContainer>
        </AuthProvider>
      </SafeAreaProvider>
    </WebFrame>
  );
}
