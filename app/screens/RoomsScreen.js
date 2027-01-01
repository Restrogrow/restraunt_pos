import { Ionicons } from '@expo/vector-icons';
import { useBottomTabBarHeight } from '@react-navigation/bottom-tabs';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { FlatList, Linking, RefreshControl, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import BillPreviewModal from '../components/BillPreviewModal';
import ScreenHeader from '../components/ScreenHeader';
import { EmptyState, ErrorState, LoadingState } from '../components/ScreenState';
import Sheet from '../components/ui/Sheet';
import { feedback } from '../components/ui/Feedback';
import FadeIn from '../components/ui/FadeIn';
import PressableScale from '../components/ui/PressableScale';
import { apiGet, apiPostJson } from '../config/api';
import { useApiData } from '../hooks/useApiData';
import { useLayout } from '../hooks/useLayout';
import { colors, font, radius, shadow, spacing } from '../theme';
import { backIfStacked } from '../utils/nav';

/**
 * Rooms (hotel / lodge) — the counter's half of the dashboard's Rooms page.
 *
 * Deliberately only what someone standing at a desk does: see who arrives and leaves today, take a
 * walk-in, confirm a request, check a guest in and out, put them in a room, mark the stay paid.
 * Setting rooms up (room types, photos, prices, house rules, tax, the printed bill, room QR codes)
 * and the occupancy report stay on the website — they are long forms and wide tables, done once,
 * sitting down. config/rooms.php and api/rooms_admin.php are the same server behind both.
 */

const STATUS = {
  Pending: { fg: '#B7791F', bg: colors.warningBg, label: 'To confirm' },
  Confirmed: { fg: colors.info, bg: colors.infoBg, label: 'Confirmed' },
  'Checked in': { fg: colors.success, bg: colors.successBg, label: 'In house' },
  'Checked out': { fg: colors.inkSoft, bg: colors.border, label: 'Checked out' },
  Cancelled: { fg: colors.danger, bg: colors.dangerBg, label: 'Cancelled' },
  Declined: { fg: colors.danger, bg: colors.dangerBg, label: 'Declined' },
};

// What a stay can become next, in the order the desk does it.
const NEXT = {
  Pending: [
    { to: 'Confirmed', label: 'Confirm', icon: 'checkmark' },
    { to: 'Declined', label: 'Decline', danger: true },
  ],
  Confirmed: [
    { to: 'Checked in', label: 'Check in', icon: 'log-in-outline' },
    { to: 'Cancelled', label: 'Cancel', danger: true },
  ],
  'Checked in': [{ to: 'Checked out', label: 'Check out', icon: 'log-out-outline' }],
};

const FILTERS = [
  { key: 'today', label: 'Today' },
  { key: 'inhouse', label: 'In house' },
  { key: 'upcoming', label: 'Upcoming' },
  { key: 'all', label: 'All' },
];

/**
 * A stay's room bill as <Receipt> data (the contract is at the top of components/Receipt.js).
 *
 * The server works the whole bill out already — nights × rooms, the owner's extra charges, the
 * discount, room tax, and the room service orders put on the stay (config/rooms.php roomBill,
 * api/rooms_admin.php?bill=ID) — so nothing is added up again here, and the slip can never
 * disagree with the website's printed bill.
 *
 * Tax: when the hotel prices rooms tax-inclusive the tax is already inside each line, so it must
 * not be added on top again — hence charges stay empty in that case. The itemised tax invoice
 * (CGST / SGST split, house rules, signature) is the website's room_bill.php; this is the counter
 * slip a guest is handed.
 */
function roomBillReceipt(bill) {
  const stay = bill.stay || {};
  const hotel = bill.hotel || {};
  const guest = bill.guest || {};
  const lines = (bill.lines || []).map((l) => ({
    name: l.detail ? `${l.label} — ${l.detail}` : l.label,
    quantity: Number(l.qty) || 1,
    price: Number(l.rate) || 0,
    lineTotal: Number(l.amount) || 0,
  }));
  // room service charged to the stay, one line each (the hotel can switch these off on the bill)
  const food = bill.show_food === false ? [] : (bill.food || []).map((f) => ({
    name: `Room service ${f.number || ''}`.trim() + (f.room ? ` · Room ${f.room}` : ''),
    quantity: 1,
    price: Number(f.total) || 0,
    lineTotal: Number(f.total) || 0,
    notes: f.items || '',
  }));
  const items = lines.concat(food);
  const subtotal = items.reduce((s, it) => s + (Number(it.lineTotal) || 0), 0);
  const inclusive = !!bill.tax_inclusive;
  const taxLines = inclusive ? [] : (bill.tax_lines || []).map((t) => [t.label, Number(t.amount) || 0]);
  const discount = Number(bill.discount) || 0;

  return {
    type: 'bill',
    title: 'Room Bill',
    restaurantName: hotel.name || undefined,
    restaurantAddress: hotel.address || undefined,
    restaurantPhone: hotel.phone || undefined,
    // The hotel's own number (its own record, not the restaurant's), so there is no landline mark
    // to go by. A room bill has always said "Phone", and a reception line usually is one, so it
    // keeps saying that rather than being relabelled "Mob" by the fallback.
    phoneLines: hotel.phone ? [{ number: hotel.phone, label: 'Phone' }] : undefined,
    businessIdLabel: hotel.tax_id_label || null,
    businessIdNo: hotel.tax_id || null,
    billNo: bill.bill_label || bill.bill_no || null,
    createdAt: bill.paid_at || undefined,
    tableLabel: stay.room_numbers ? `Room ${stay.room_numbers}` : (stay.type || 'Room'),
    customer: guest.name ? { name: guest.name, phone: guest.phone || '' } : null,
    status: bill.paid ? 'Paid' : Number(bill.advance) > 0 ? 'Partially Paid' : 'Unpaid',
    items,
    subtotal,
    charges: taxLines,
    tax: 0,
    discounts: discount > 0 ? [['Discount', discount]] : [],
    taxName: bill.tax_name || undefined,
    taxPercent: bill.tax_percent || undefined,
    total: Number(bill.grand_total) || 0,
    dueAmount: Number(bill.balance) || 0,
    currency: bill.currency || '₹',
  };
}

function addDays(ymd, n) {
  const d = new Date(`${ymd}T00:00:00`);
  d.setDate(d.getDate() + n);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** "3 Dec" — short, because a booking card shows two of them side by side. */
function pretty(ymd) {
  if (!ymd) return '';
  const d = new Date(`${ymd}T00:00:00`);
  if (Number.isNaN(d.getTime())) return ymd;
  return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
}

export default function RoomsScreen({ navigation }) {
  const tabBarHeight = useBottomTabBarHeight();
  const { gutter } = useLayout();
  const [filter, setFilter] = useState('today');
  const [busy, setBusy] = useState(null);
  const [open, setOpen] = useState(null); // the booking whose sheet is open
  const [adding, setAdding] = useState(false);
  const [billPreview, setBillPreview] = useState(null);
  const [printing, setPrinting] = useState(null);

  const fetcher = useCallback(() => apiGet('/api/rooms_admin.php'), []);
  const { data, loading, refreshing, error, refresh, reload } = useApiData(fetcher, {
    pollInterval: 60000,
    cacheKey: 'rooms',
    refetchOnFocus: true,
  });

  const today = data?.today || '';
  const cur = data?.currency || '₹';
  const canEdit = data?.can_edit !== false;
  const bookings = useMemo(() => data?.bookings || [], [data]);

  const list = useMemo(() => {
    const live = (b) => ['Pending', 'Confirmed', 'Checked in'].includes(b.status);
    const rows = bookings.filter((b) => {
      if (filter === 'all') return true;
      if (filter === 'inhouse') return b.status === 'Checked in';
      if (filter === 'today') return live(b) && (b.in === today || b.out === today || (b.in < today && b.out > today));
      if (filter === 'upcoming') return live(b) && b.in > today;
      return true;
    });
    // arrivals first, then the rest by date — the desk works forwards
    return rows.sort((a, b) => String(a.in).localeCompare(String(b.in)) || a.id - b.id);
  }, [bookings, filter, today]);

  const stats = data?.stats || {};

  // The stay's bill on the counter's printer. The desk prints this when a guest checks out, so it
  // asks the server for the worked-out bill every time rather than reusing the list row, which
  // carries no extras, discount or tax.
  const printBill = async (b) => {
    setPrinting(b.id);
    try {
      const res = await apiGet(`/api/rooms_admin.php?bill=${b.id}`);
      if (!res?.success || !res.bill) throw new Error(res?.message || 'Could not work out the bill');
      setBillPreview(roomBillReceipt(res.bill));
    } catch (e) {
      feedback.errorFrom(e, 'Could not open the bill');
    } finally {
      setPrinting(null);
    }
  };

  const act = async (b, to) => {
    if (to === 'Cancelled' || to === 'Declined') {
      const ok = await feedback.confirm({
        title: `${to === 'Declined' ? 'Decline' : 'Cancel'} ${b.name}'s stay?`,
        message: `${b.type} · ${pretty(b.in)} to ${pretty(b.out)}. The room goes back on sale for those nights.`,
        confirmText: to === 'Declined' ? 'Decline' : 'Cancel stay',
        danger: true,
      });
      if (!ok) return;
    }
    setBusy(b.id);
    try {
      const res = await apiPostJson('/api/rooms_admin.php', { action: 'status', id: b.id, status: to });
      if (!res.success) throw new Error(res.message || 'Could not update the stay');
      feedback.success(`${b.name}: ${STATUS[to]?.label || to}`);
      setOpen(null);
      // the server decides room numbers and what is free, so always re-read rather than guess
      reload('background');
    } catch (e) {
      feedback.errorFrom(e, 'Could not update the stay');
    } finally {
      setBusy(null);
    }
  };

  const markPaid = async (b) => {
    const due = Number(b.total || 0) - Number(b.advance || 0);
    const ok = await feedback.confirm({
      title: `Mark ${b.name}'s stay paid?`,
      message: `${cur}${due.toFixed(2)} still due${b.food?.orders ? `, plus ${b.food.orders} room service order${b.food.orders > 1 ? 's' : ''} on the bill` : ''}. Room service on this bill is marked paid too.`,
      confirmText: 'Mark paid',
    });
    if (!ok) return;
    setBusy(b.id);
    try {
      const res = await apiPostJson('/api/rooms_admin.php', { action: 'paid', id: b.id, paid: 1, method: 'Cash' });
      if (!res.success) throw new Error(res.message || 'Could not mark it paid');
      feedback.success('Marked paid');
      setOpen(null);
      reload('background');
    } catch (e) {
      feedback.errorFrom(e, 'Could not mark it paid');
    } finally {
      setBusy(null);
    }
  };

  // Rooms switched off for this restaurant: say where to switch it on rather than an empty page.
  if (data && data.enabled === false) {
    return (
      <View style={styles.fill}>
        <ScreenHeader eyebrow="Hotel and lodge" title="Rooms" onBack={backIfStacked(navigation)} />
        <EmptyState
          icon="bed-outline"
          title="Rooms is switched off"
          subtitle="Turn Rooms on in the dashboard (Settings › Ordering) to take room bookings. Your room types and prices are set up there too."
        />
      </View>
    );
  }

  return (
    <View style={styles.fill}>
      <ScreenHeader
        eyebrow={stats.rooms ? `${stats.occupied || 0} of ${stats.rooms} rooms in use` : 'Hotel and lodge'}
        title="Rooms"
        onBack={backIfStacked(navigation)}
      />

      {loading && !data ? (
        <LoadingState gutter={gutter} />
      ) : error && !data ? (
        <ErrorState message={error} onRetry={refresh} />
      ) : (
        <FlatList
          data={list}
          keyExtractor={(b) => String(b.id)}
          contentContainerStyle={{ paddingHorizontal: gutter, paddingTop: spacing.md, paddingBottom: tabBarHeight + spacing.xxl, gap: spacing.md, flexGrow: 1 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.primary} colors={[colors.primary]} />}
          ListHeaderComponent={
            <View style={{ gap: spacing.md, marginBottom: spacing.md }}>
              <View style={styles.stats}>
                <Stat icon="log-in-outline" tint={colors.success} bg={colors.successBg} n={stats.arrivals || 0} label="Arriving" />
                <Stat icon="log-out-outline" tint={colors.info} bg={colors.infoBg} n={stats.departures || 0} label="Leaving" />
                <Stat icon="time-outline" tint="#B7791F" bg={colors.warningBg} n={stats.pending || 0} label="To confirm" />
                <Stat icon="bed-outline" tint={colors.purple} bg={colors.purpleBg} n={Math.max(0, (stats.rooms || 0) - (stats.occupied || 0))} label="Free" />
              </View>
              <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: spacing.sm }}>
                {FILTERS.map((f) => {
                  const on = f.key === filter;
                  return (
                    <PressableScale key={f.key} feedback="select" style={[styles.chip, on && styles.chipOn]} onPress={() => setFilter(f.key)}>
                      <Text style={[styles.chipText, on && { color: '#fff' }]}>{f.label}</Text>
                    </PressableScale>
                  );
                })}
              </ScrollView>
            </View>
          }
          ListEmptyComponent={
            <EmptyState
              icon="bed-outline"
              title={filter === 'today' ? 'Nothing happening today' : 'No stays here'}
              subtitle={
                filter === 'today'
                  ? 'Nobody is arriving or leaving today. Tap "All" to see every stay, or add a walk-in below.'
                  : 'Room requests from your website and walk-ins you add show up here.'
              }
            />
          }
          renderItem={({ item: b, index }) => (
            <FadeIn index={index}>
              <BookingCard
                b={b}
                cur={cur}
                today={today}
                busy={busy === b.id}
                canEdit={canEdit}
                onOpen={() => setOpen(b)}
                onAct={act}
              />
            </FadeIn>
          )}
        />
      )}

      {canEdit && data?.enabled !== false ? (
        <PressableScale style={[styles.fab, shadow.md, { bottom: tabBarHeight + spacing.lg }]} onPress={() => setAdding(true)} accessibilityLabel="Add a booking">
          <Ionicons name="add" size={24} color="#fff" />
        </PressableScale>
      ) : null}

      <BookingSheet
        b={open}
        cur={cur}
        canEdit={canEdit}
        busy={busy === open?.id}
        printing={printing === open?.id}
        onClose={() => setOpen(null)}
        onAct={act}
        onPaid={markPaid}
        onPrint={printBill}
        onSaved={() => {
          setOpen(null);
          reload('background');
        }}
      />

      <AddBookingSheet
        visible={adding}
        types={data?.types || []}
        today={today}
        cur={cur}
        onClose={() => setAdding(false)}
        onAdded={() => {
          setAdding(false);
          reload('background');
        }}
      />

      <BillPreviewModal visible={!!billPreview} data={billPreview} onClose={() => setBillPreview(null)} />
    </View>
  );
}

function Stat({ icon, tint, bg, n, label }) {
  return (
    <View style={[styles.stat, shadow.sm]}>
      <View style={[styles.statIcon, { backgroundColor: bg }]}>
        <Ionicons name={icon} size={15} color={tint} />
      </View>
      <Text style={styles.statN}>{n}</Text>
      <Text style={styles.statLabel} numberOfLines={1}>{label}</Text>
    </View>
  );
}

function BookingCard({ b, cur, today, busy, canEdit, onOpen, onAct }) {
  const st = STATUS[b.status] || STATUS.Pending;
  const actions = canEdit ? NEXT[b.status] || [] : [];
  const arrivingToday = b.in === today && ['Pending', 'Confirmed'].includes(b.status);
  const leavingToday = b.out === today && b.status === 'Checked in';

  return (
    <PressableScale style={[styles.card, shadow.sm]} onPress={onOpen} scale={0.995}>
      <View style={styles.top}>
        <View style={styles.nights}>
          <Text style={styles.nightsN}>{b.nights}</Text>
          <Text style={styles.nightsLabel}>night{b.nights === 1 ? '' : 's'}</Text>
        </View>
        <View style={{ flex: 1 }}>
          <Text style={styles.name} numberOfLines={1}>{b.name}</Text>
          <Text style={styles.meta} numberOfLines={1}>
            {b.type} · {pretty(b.in)} → {pretty(b.out)}
            {b.rooms > 1 ? ` · ${b.rooms} rooms` : ''}
          </Text>
          <Text style={styles.meta2} numberOfLines={1}>
            {b.room_numbers ? `Room ${b.room_numbers}` : 'No room given yet'}
            {' · '}
            {cur}{Number(b.total || 0).toFixed(0)}
            {b.paid ? ' · paid' : ''}
          </Text>
        </View>
        <View style={{ alignItems: 'flex-end', gap: 4 }}>
          <View style={[styles.status, { backgroundColor: st.bg }]}>
            <Text style={[styles.statusText, { color: st.fg }]}>{st.label}</Text>
          </View>
          {arrivingToday ? <Text style={styles.todayTag}>arrives today</Text> : null}
          {leavingToday ? <Text style={styles.todayTag}>leaves today</Text> : null}
        </View>
      </View>

      {b.food?.orders ? (
        <View style={styles.food}>
          <Ionicons name="restaurant-outline" size={13} color={colors.inkSoft} />
          <Text style={styles.foodText}>
            {b.food.orders} room service order{b.food.orders > 1 ? 's' : ''} on the bill · {cur}{Number(b.food.total || 0).toFixed(0)}
          </Text>
        </View>
      ) : null}

      {actions.length ? (
        <View style={styles.actions}>
          {b.phone ? (
            <PressableScale style={styles.call} onPress={() => Linking.openURL(`tel:${b.phone}`).catch(() => {})} accessibilityLabel="Call guest">
              <Ionicons name="call" size={16} color={colors.primary} />
            </PressableScale>
          ) : null}
          <View style={{ flex: 1 }} />
          {actions.map((a) => (
            <PressableScale
              key={a.to}
              style={[styles.act, a.danger ? styles.actDanger : styles.actGo]}
              onPress={() => onAct(b, a.to)}
              disabled={busy}
              feedback={a.danger ? 'warning' : 'press'}
            >
              {a.icon ? <Ionicons name={a.icon} size={15} color="#fff" /> : null}
              <Text style={[styles.actText, a.danger && { color: colors.danger }]}>{a.label}</Text>
            </PressableScale>
          ))}
        </View>
      ) : null}
    </PressableScale>
  );
}

/** The whole stay, plus the two things done from a phone: give it a room, and settle it. */
function BookingSheet({ b, cur, canEdit, busy, printing, onClose, onAct, onPaid, onPrint, onSaved }) {
  const [rooms, setRooms] = useState('');
  const [saving, setSaving] = useState(false);

  // the text box follows whichever stay was opened (and is not reset while it is being typed in)
  const id = b?.id;
  const numbers = b?.room_numbers || '';
  useEffect(() => {
    if (id) setRooms(numbers);
    // only when a different stay is opened, so re-polling the list can't wipe what is half-typed
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  if (!b) return null;
  const st = STATUS[b.status] || STATUS.Pending;
  const due = Number(b.total || 0) - Number(b.advance || 0);
  const actions = canEdit ? NEXT[b.status] || [] : [];

  const saveRooms = async () => {
    setSaving(true);
    try {
      const res = await apiPostJson('/api/rooms_admin.php', { action: 'assign', id: b.id, room_numbers: rooms.split(',').map((s) => s.trim()).filter(Boolean) });
      if (!res.success) throw new Error(res.message || 'Could not save the room');
      feedback.success(rooms.trim() ? `Room ${rooms.trim()}` : 'Room cleared');
      onSaved();
    } catch (e) {
      feedback.errorFrom(e, 'Could not save the room');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet visible={!!b} onClose={onClose} title={b.name} subtitle={`${b.type} · ${pretty(b.in)} → ${pretty(b.out)} · ${b.nights} night${b.nights === 1 ? '' : 's'}`}>
      <View style={{ gap: spacing.md }}>
        <View style={styles.rowWrap}>
          <View style={[styles.status, { backgroundColor: st.bg }]}>
            <Text style={[styles.statusText, { color: st.fg }]}>{st.label}</Text>
          </View>
          {b.paid ? (
            <View style={[styles.status, { backgroundColor: colors.successBg }]}>
              <Text style={[styles.statusText, { color: colors.success }]}>Paid</Text>
            </View>
          ) : null}
          {b.source ? <Text style={styles.sheetMeta}>{b.source === 'website' ? 'From the website' : b.source}</Text> : null}
        </View>

        <Line label="Guests" value={`${b.guests} guest${b.guests === 1 ? '' : 's'} · ${b.rooms} room${b.rooms === 1 ? '' : 's'}`} />
        {b.phone ? <Line label="Phone" value={b.phone} onPress={() => Linking.openURL(`tel:${b.phone}`).catch(() => {})} /> : null}
        <Line label="Per night" value={`${cur}${Number(b.price || 0).toFixed(2)}`} />
        <Line label="Total" value={`${cur}${Number(b.total || 0).toFixed(2)}`} />
        {Number(b.advance || 0) > 0 ? <Line label="Advance paid" value={`${cur}${Number(b.advance).toFixed(2)}`} /> : null}
        {!b.paid ? <Line label="Still due" value={`${cur}${due.toFixed(2)}`} strong /> : null}
        {b.food?.orders ? <Line label="Room service" value={`${b.food.orders} order${b.food.orders > 1 ? 's' : ''} · ${cur}${Number(b.food.total || 0).toFixed(0)}`} /> : null}
        {b.notes ? <Line label="Guest note" value={b.notes} /> : null}

        {canEdit ? (
          <View style={{ gap: spacing.sm }}>
            <Text style={styles.fieldLabel}>Room number{b.rooms > 1 ? 's' : ''}</Text>
            <View style={styles.roomRow}>
              <TextInput
                value={rooms}
                onChangeText={setRooms}
                placeholder={b.rooms > 1 ? 'e.g. 101, 102' : 'e.g. 101'}
                placeholderTextColor={colors.muted}
                style={styles.input}
                autoCapitalize="characters"
              />
              <PressableScale style={[styles.act, styles.actGo, saving && { opacity: 0.6 }]} onPress={saveRooms} disabled={saving}>
                <Text style={styles.actText}>Save</Text>
              </PressableScale>
            </View>
            <Text style={styles.hint}>
              Must be {b.rooms > 1 ? `${b.rooms} of ` : 'one of '}this room type's numbers, and free for these nights.
            </Text>
          </View>
        ) : null}

        <View style={styles.sheetActions}>
          <PressableScale
            style={[styles.act, styles.actPrint, printing && { opacity: 0.6 }]}
            onPress={() => onPrint(b)}
            disabled={printing}
            accessibilityLabel="Print the room bill"
          >
            <Ionicons name="print-outline" size={15} color={colors.primary} />
            <Text style={[styles.actText, { color: colors.primary }]}>{printing ? 'Opening…' : 'Print bill'}</Text>
          </PressableScale>
          {canEdit && !b.paid && ['Checked in', 'Checked out'].includes(b.status) ? (
            <PressableScale style={[styles.act, styles.actPay]} onPress={() => onPaid(b)} disabled={busy}>
              <Ionicons name="cash-outline" size={15} color="#fff" />
              <Text style={styles.actText}>Mark paid</Text>
            </PressableScale>
          ) : null}
          {actions.map((a) => (
            <PressableScale
              key={a.to}
              style={[styles.act, a.danger ? styles.actDanger : styles.actGo]}
              onPress={() => onAct(b, a.to)}
              disabled={busy}
              feedback={a.danger ? 'warning' : 'press'}
            >
              {a.icon ? <Ionicons name={a.icon} size={15} color="#fff" /> : null}
              <Text style={[styles.actText, a.danger && { color: colors.danger }]}>{a.label}</Text>
            </PressableScale>
          ))}
        </View>

        <Text style={styles.hint}>
          Print bill puts this stay on the counter's printer. The full tax invoice with house rules and a signature,
          plus room photos and prices and the occupancy report, are on the website.
        </Text>
      </View>
    </Sheet>
  );
}

function Line({ label, value, strong, onPress }) {
  const body = (
    <View style={styles.line}>
      <Text style={styles.lineLabel}>{label}</Text>
      <Text style={[styles.lineValue, strong && { fontFamily: font.bold, color: colors.ink }, onPress && { color: colors.primary }]} numberOfLines={2}>
        {value}
      </Text>
    </View>
  );
  return onPress ? <PressableScale onPress={onPress}>{body}</PressableScale> : body;
}

/** A walk-in or a stay taken over the phone. Confirmed straight away, like the website's form. */
function AddBookingSheet({ visible, types, today, cur, onClose, onAdded }) {
  const live = useMemo(() => (types || []).filter((t) => t.active), [types]);
  const [typeId, setTypeId] = useState(null);
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [nights, setNights] = useState(1);
  const [guests, setGuests] = useState(2);
  const [rooms, setRooms] = useState(1);
  const [saving, setSaving] = useState(false);
  const [free, setFree] = useState(null);

  const checkIn = today;
  const checkOut = today ? addDays(today, nights) : '';
  const type = live.find((t) => t.id === typeId) || live[0] || null;

  // what is actually free for those nights, straight from the server — the same check it will
  // run again on save, so the desk is never told "full" only after typing everything in
  const loadFree = useCallback(async () => {
    if (!checkIn || !checkOut) return;
    try {
      const res = await apiGet(`/api/rooms_admin.php?free=1&in=${checkIn}&out=${checkOut}`);
      setFree(res.success ? res.free || {} : null);
    } catch (e) {
      setFree(null);
    }
  }, [checkIn, checkOut]);

  // asked for again whenever the sheet opens or the nights change — never during render, which
  // would fire a request on every keystroke in the name field
  useEffect(() => {
    if (visible) loadFree();
  }, [visible, loadFree]);

  const freeNow = type && free ? Number(free[type.id] ?? 0) : null;

  const save = async () => {
    if (!type) return feedback.error('Add a room type on the website first.');
    if (!name.trim()) return feedback.error('Enter the guest’s name.');
    if (String(phone).replace(/\D/g, '').length < 10) return feedback.error('Enter a 10-digit phone number.');
    setSaving(true);
    try {
      // the field names the server reads (api/rooms_admin.php › add_booking): in / out / name /
      // phone, not the column names — sending check_in / guest_name silently books nobody
      const res = await apiPostJson('/api/rooms_admin.php', {
        action: 'add_booking',
        booking: {
          room_type_id: type.id,
          name: name.trim(),
          phone: phone.trim(),
          in: checkIn,
          out: checkOut,
          guests,
          rooms,
        },
      });
      if (!res.success) throw new Error(res.message || 'Could not add the booking');
      feedback.success(`${name.trim()} booked · ${pretty(checkIn)} → ${pretty(checkOut)}`);
      setName('');
      setPhone('');
      setNights(1);
      setGuests(2);
      setRooms(1);
      onAdded();
    } catch (e) {
      feedback.errorFrom(e, 'Could not add the booking');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet visible={visible} onClose={onClose} title="New booking" subtitle="A walk-in or a stay taken over the phone">
      <View style={{ gap: spacing.md }}>
        {!live.length ? (
          <Text style={styles.hint}>No room types yet. Add them on the website first (Rooms › Room types).</Text>
        ) : (
          <>
            <Text style={styles.fieldLabel}>Room type</Text>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: spacing.sm }}>
              {live.map((t) => {
                const on = (type?.id ?? null) === t.id;
                return (
                  <PressableScale key={t.id} feedback="select" style={[styles.chip, on && styles.chipOn]} onPress={() => setTypeId(t.id)}>
                    <Text style={[styles.chipText, on && { color: '#fff' }]}>
                      {t.name} · {cur}{Number(t.price || 0).toFixed(0)}
                    </Text>
                  </PressableScale>
                );
              })}
            </ScrollView>

            <Text style={styles.fieldLabel}>Guest</Text>
            <TextInput value={name} onChangeText={setName} placeholder="Name" placeholderTextColor={colors.muted} style={styles.input} />
            <TextInput
              value={phone}
              onChangeText={setPhone}
              placeholder="Phone"
              placeholderTextColor={colors.muted}
              style={styles.input}
              keyboardType="phone-pad"
              maxLength={15}
            />

            <Counter label="Nights" value={nights} min={1} max={60} onChange={setNights} />
            <Counter label="Guests" value={guests} min={1} max={30} onChange={setGuests} />
            <Counter label="Rooms" value={rooms} min={1} max={20} onChange={setRooms} />

            <View style={styles.summary}>
              <Text style={styles.summaryText}>
                {pretty(checkIn)} → {pretty(checkOut)}
                {type ? ` · ${cur}${(Number(type.price || 0) * nights * rooms).toFixed(0)} total` : ''}
              </Text>
              {freeNow === null ? null : (
                <Text style={[styles.summaryFree, freeNow < rooms && { color: colors.danger }]}>
                  {freeNow < rooms
                    ? `Only ${freeNow} free for these nights`
                    : `${freeNow} free for these nights`}
                </Text>
              )}
            </View>

            <PressableScale
              style={[styles.saveBtn, (saving || (freeNow !== null && freeNow < rooms)) && { opacity: 0.5 }]}
              onPress={save}
              disabled={saving || (freeNow !== null && freeNow < rooms)}
            >
              <Ionicons name="checkmark" size={17} color="#fff" />
              <Text style={styles.saveText}>{saving ? 'Booking…' : 'Book the stay'}</Text>
            </PressableScale>
            <Text style={styles.hint}>Confirmed straight away. Give them a room number afterwards by tapping the stay.</Text>
          </>
        )}
      </View>
    </Sheet>
  );
}

function Counter({ label, value, min, max, onChange }) {
  return (
    <View style={styles.counter}>
      <Text style={styles.counterLabel}>{label}</Text>
      <View style={styles.counterBtns}>
        <PressableScale style={styles.counterBtn} onPress={() => onChange(Math.max(min, value - 1))} disabled={value <= min}>
          <Ionicons name="remove" size={17} color={value <= min ? colors.muted : colors.ink} />
        </PressableScale>
        <Text style={styles.counterValue}>{value}</Text>
        <PressableScale style={styles.counterBtn} onPress={() => onChange(Math.min(max, value + 1))} disabled={value >= max}>
          <Ionicons name="add" size={17} color={value >= max ? colors.muted : colors.ink} />
        </PressableScale>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1, backgroundColor: colors.bg },
  stats: { flexDirection: 'row', gap: spacing.sm },
  stat: { flex: 1, backgroundColor: colors.surface, borderRadius: radius.lg, paddingVertical: spacing.sm, alignItems: 'center', gap: 2 },
  statIcon: { width: 30, height: 30, borderRadius: 10, alignItems: 'center', justifyContent: 'center', marginBottom: 2 },
  statN: { fontFamily: font.bold, fontSize: 17, color: colors.ink },
  statLabel: { fontFamily: font.regular, fontSize: 10.5, color: colors.muted },
  chip: { paddingHorizontal: 14, height: 34, borderRadius: radius.pill, backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center' },
  chipOn: { backgroundColor: colors.ink },
  chipText: { fontFamily: font.medium, fontSize: 12.5, color: colors.inkSoft },
  card: { backgroundColor: colors.surface, borderRadius: radius.lg, padding: spacing.md, gap: spacing.sm },
  top: { flexDirection: 'row', alignItems: 'center', gap: spacing.md },
  nights: { width: 52, paddingVertical: 8, borderRadius: 13, backgroundColor: colors.primaryLight, alignItems: 'center' },
  nightsN: { fontFamily: font.bold, fontSize: 17, color: colors.primary },
  nightsLabel: { fontFamily: font.medium, fontSize: 9.5, color: colors.primary },
  name: { fontFamily: font.semiBold, fontSize: 15, color: colors.ink },
  meta: { fontFamily: font.regular, fontSize: 12.5, color: colors.muted, marginTop: 1 },
  meta2: { fontFamily: font.regular, fontSize: 11.5, color: colors.muted, marginTop: 1 },
  status: { borderRadius: radius.pill, paddingHorizontal: 9, paddingVertical: 3 },
  statusText: { fontFamily: font.semiBold, fontSize: 11 },
  todayTag: { fontFamily: font.medium, fontSize: 10, color: colors.inkSoft },
  food: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: colors.bg, borderRadius: radius.sm, paddingHorizontal: spacing.sm, paddingVertical: 6 },
  foodText: { fontFamily: font.regular, fontSize: 11.5, color: colors.inkSoft },
  actions: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm, paddingTop: spacing.sm, borderTopWidth: 1, borderTopColor: colors.border },
  call: { width: 40, height: 40, borderRadius: 13, backgroundColor: colors.primaryLight, alignItems: 'center', justifyContent: 'center' },
  act: { flexDirection: 'row', alignItems: 'center', gap: 5, height: 40, paddingHorizontal: 14, borderRadius: 12 },
  actGo: { backgroundColor: colors.success },
  actPay: { backgroundColor: colors.primary },
  actDanger: { borderWidth: 1.5, borderColor: colors.danger },
  actPrint: { borderWidth: 1.5, borderColor: colors.primary },
  actText: { fontFamily: font.semiBold, fontSize: 13, color: '#fff' },
  fab: { position: 'absolute', right: spacing.lg, width: 54, height: 54, borderRadius: 27, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  rowWrap: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm, flexWrap: 'wrap' },
  sheetMeta: { fontFamily: font.regular, fontSize: 12, color: colors.muted },
  line: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: spacing.md },
  lineLabel: { fontFamily: font.regular, fontSize: 13, color: colors.muted },
  lineValue: { fontFamily: font.semiBold, fontSize: 13, color: colors.inkSoft, flexShrink: 1, textAlign: 'right' },
  fieldLabel: { fontFamily: font.semiBold, fontSize: 12, color: colors.muted, textTransform: 'uppercase', letterSpacing: 0.6 },
  roomRow: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
  input: {
    flex: 1,
    height: 46,
    borderRadius: radius.md,
    backgroundColor: colors.bg,
    borderWidth: 1,
    borderColor: colors.border,
    paddingHorizontal: spacing.md,
    fontFamily: font.regular,
    fontSize: 14,
    color: colors.ink,
  },
  hint: { fontFamily: font.regular, fontSize: 11.5, color: colors.muted, lineHeight: 17 },
  sheetActions: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm, flexWrap: 'wrap', paddingTop: spacing.sm, borderTopWidth: 1, borderTopColor: colors.border },
  counter: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  counterLabel: { fontFamily: font.medium, fontSize: 13.5, color: colors.ink },
  counterBtns: { flexDirection: 'row', alignItems: 'center', gap: spacing.md },
  counterBtn: { width: 36, height: 36, borderRadius: 12, backgroundColor: colors.bg, borderWidth: 1, borderColor: colors.border, alignItems: 'center', justifyContent: 'center' },
  counterValue: { fontFamily: font.bold, fontSize: 15, color: colors.ink, minWidth: 24, textAlign: 'center' },
  summary: { backgroundColor: colors.bg, borderRadius: radius.md, padding: spacing.md, gap: 3 },
  summaryText: { fontFamily: font.semiBold, fontSize: 13, color: colors.ink },
  summaryFree: { fontFamily: font.regular, fontSize: 12, color: colors.success },
  saveBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 7, height: 50, borderRadius: radius.md, backgroundColor: colors.primary },
  saveText: { fontFamily: font.semiBold, fontSize: 15, color: '#fff' },
});
