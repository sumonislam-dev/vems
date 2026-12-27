import { DateTimePicker } from '@expo/ui/community/datetime-picker';
import { useState, type ReactNode } from 'react';
import { FlatList, Modal, Platform, Pressable, StyleSheet, TextInput, View } from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';

import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatDate } from '@/lib/format';

/** Form controls beyond the plain TextField: chips, date/time and a searchable list */

type FieldProps = { label: string; error?: string; hint?: string; children: ReactNode };

/** A label, the control, then the error or a hint under it */
export function Field({ label, error, hint, children }: FieldProps) {
  const theme = useTheme();

  return (
    <View style={styles.field}>
      <ThemedText type="smallBold">{label}</ThemedText>
      {children}
      {error ? (
        <ThemedText type="small" style={{ color: theme.danger }}>
          {error}
        </ThemedText>
      ) : hint ? (
        <ThemedText type="small" themeColor="textSecondary">
          {hint}
        </ThemedText>
      ) : null}
    </View>
  );
}

/** Looks like a text input; opens something when pressed */
function FieldButton({ text, placeholder, onPress, error }: { text?: string; placeholder: string; onPress: () => void; error?: boolean }) {
  const theme = useTheme();

  return (
    <Pressable
      accessibilityRole="button"
      onPress={onPress}
      style={({ pressed }) => [
        styles.input,
        { backgroundColor: theme.background, borderColor: error ? theme.danger : theme.border, opacity: pressed ? 0.7 : 1 },
      ]}>
      <ThemedText numberOfLines={1} themeColor={text ? 'text' : 'textSecondary'}>
        {text || placeholder}
      </ThemedText>
    </Pressable>
  );
}

type ChipsProps<T extends string> = {
  options: { value: T; label: string }[];
  value: T | null;
  onChange: (value: T) => void;
};

/** One choice out of a few, all visible */
export function Chips<T extends string>({ options, value, onChange }: ChipsProps<T>) {
  const theme = useTheme();

  return (
    <View style={styles.chips} accessibilityRole="radiogroup">
      {options.map((option) => {
        const selected = option.value === value;
        return (
          <Pressable
            key={option.value}
            accessibilityRole="radio"
            accessibilityState={{ selected }}
            onPress={() => onChange(option.value)}
            style={[
              styles.chip,
              selected
                ? { backgroundColor: theme.primary, borderColor: theme.primary }
                : { backgroundColor: theme.background, borderColor: theme.border },
            ]}>
            <ThemedText type="smallBold" style={{ color: selected ? theme.onPrimary : theme.text }}>
              {option.label}
            </ThemedText>
          </Pressable>
        );
      })}
    </View>
  );
}

/** "2026-12-28" ↔ a Date at local midnight. The picker works in the phone's time zone both ways. */
function ymdToDate(value: string): Date {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day);
}

function dateToYmd(date: Date): string {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** "09:30" ↔ a Date with that local time */
function hmToDate(value: string | null): Date {
  const date = new Date();
  if (value) {
    const [hours, minutes] = value.split(':').map(Number);
    date.setHours(hours, minutes, 0, 0);
  } else {
    // Nothing chosen yet: start at the next full hour
    date.setHours(date.getHours() + 1, 0, 0, 0);
  }
  return date;
}

function dateToHm(date: Date): string {
  return `${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function pad(value: number): string {
  return String(value).padStart(2, '0');
}

type PickerFieldProps = {
  mode: 'date' | 'time';
  /** "2026-12-28" for a date, "09:30" for a time */
  value: string | null;
  onChange: (value: string) => void;
  placeholder?: string;
  error?: string;
};

/**
 * A date or a 24-hour time. Android opens the system dialog when pressed;
 * iOS shows its compact picker in place.
 */
export function PickerField({ mode, value, onChange, placeholder = 'Choose', error }: PickerFieldProps) {
  const theme = useTheme();
  const [open, setOpen] = useState(false);
  const date = mode === 'date' ? (value ? ymdToDate(value) : new Date()) : hmToDate(value);
  const select = (picked: Date) => onChange(mode === 'date' ? dateToYmd(picked) : dateToHm(picked));

  if (Platform.OS === 'ios') {
    return (
      <View style={styles.iosPicker}>
        <DateTimePicker value={date} mode={mode} display="compact" accentColor={theme.primary} onValueChange={(_, picked) => select(picked)} />
      </View>
    );
  }

  return (
    <>
      <FieldButton
        text={value ? (mode === 'date' ? formatDate(value) : value) : undefined}
        placeholder={placeholder}
        onPress={() => setOpen(true)}
        error={Boolean(error)}
      />
      {/* The dialog opens when mounted; unmount it once it closes */}
      {open ? (
        <DateTimePicker
          value={date}
          mode={mode}
          is24Hour
          accentColor={theme.primary}
          onValueChange={(_, picked) => {
            setOpen(false);
            select(picked);
          }}
          onDismiss={() => setOpen(false)}
        />
      ) : null}
    </>
  );
}

export type Choice = { value: number; label: string; detail?: string | null };

type SelectFieldProps = {
  title: string;
  options: Choice[];
  placeholder: string;
  error?: string;
} & (
  | { multiple?: false; value: number | null; onChange: (value: number | null) => void; optional?: boolean }
  | { multiple: true; value: number[]; onChange: (value: number[]) => void; optional?: never }
);

/**
 * Pick one (or several) from a long list, in a sheet with a search box.
 * An optional single choice can be cleared with "None".
 */
export function SelectField(props: SelectFieldProps) {
  const [open, setOpen] = useState(false);
  const selected = props.multiple ? props.value : props.value === null ? [] : [props.value];
  const labels = props.options.filter((option) => selected.includes(option.value)).map((option) => option.label);

  return (
    <>
      <FieldButton
        text={labels.length > 2 ? `${labels.slice(0, 2).join(', ')} +${labels.length - 2}` : labels.join(', ')}
        placeholder={props.placeholder}
        onPress={() => setOpen(true)}
        error={Boolean(props.error)}
      />
      {open ? (
        <ChoiceSheet
          title={props.title}
          options={props.options}
          selected={selected}
          multiple={Boolean(props.multiple)}
          optional={Boolean(props.optional)}
          onClose={() => setOpen(false)}
          onSelect={(value) => {
            if (props.multiple) {
              props.onChange(selected.includes(value) ? selected.filter((id) => id !== value) : [...selected, value]);
            } else {
              props.onChange(value);
              setOpen(false);
            }
          }}
          onClear={
            props.multiple
              ? undefined
              : () => {
                  props.onChange(null);
                  setOpen(false);
                }
          }
        />
      ) : null}
    </>
  );
}

type ChoiceSheetProps = {
  title: string;
  options: Choice[];
  selected: number[];
  multiple: boolean;
  optional: boolean;
  onSelect: (value: number) => void;
  onClear?: () => void;
  onClose: () => void;
};

function ChoiceSheet({ title, options, selected, multiple, optional, onSelect, onClear, onClose }: ChoiceSheetProps) {
  const theme = useTheme();
  const [search, setSearch] = useState('');
  const term = search.trim().toLowerCase();
  const shown = term
    ? options.filter((option) => `${option.label} ${option.detail ?? ''}`.toLowerCase().includes(term))
    : options;

  return (
    <SheetFrame title={title} onClose={onClose} closeLabel={multiple ? 'Done' : 'Close'}>
      {options.length > 8 ? (
        <TextInput
          value={search}
          onChangeText={setSearch}
          placeholder="Search"
          placeholderTextColor={theme.textSecondary}
          autoCorrect={false}
          style={[styles.input, styles.search, { color: theme.text, backgroundColor: theme.background, borderColor: theme.border }]}
        />
      ) : null}
      <FlatList
        data={shown}
        keyExtractor={(option) => String(option.value)}
        keyboardShouldPersistTaps="handled"
        ListHeaderComponent={
          optional && onClear && !term ? <ChoiceRow label="None" selected={selected.length === 0} onPress={onClear} /> : undefined
        }
        ListEmptyComponent={
          <ThemedText themeColor="textSecondary" style={styles.empty}>
            Nothing matches “{search}”.
          </ThemedText>
        }
        renderItem={({ item }) => (
          <ChoiceRow
            label={item.label}
            detail={item.detail}
            selected={selected.includes(item.value)}
            onPress={() => onSelect(item.value)}
          />
        )}
      />
    </SheetFrame>
  );
}

/** One row of a list in a sheet, with a tick when chosen */
export function ChoiceRow({
  label,
  detail,
  selected,
  onPress,
}: {
  label: string;
  detail?: string | null;
  selected: boolean;
  onPress: () => void;
}) {
  const theme = useTheme();

  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityState={{ checked: selected }}
      onPress={onPress}
      style={({ pressed }) => [styles.row, { borderColor: theme.border, opacity: pressed ? 0.6 : 1 }]}>
      <View style={styles.rowText}>
        <ThemedText>{label}</ThemedText>
        {detail ? (
          <ThemedText type="small" themeColor="textSecondary">
            {detail}
          </ThemedText>
        ) : null}
      </View>
      {selected ? <ThemedText style={{ color: theme.primary, fontWeight: 700 }}>✓</ThemedText> : null}
    </Pressable>
  );
}

/**
 * A full-height sheet with a title and a close button, for lists (a
 * FlatList inside, so no ScrollView around it). Render it only while open.
 */
export function SheetFrame({
  title,
  onClose,
  closeLabel = 'Close',
  children,
}: {
  title: string;
  onClose: () => void;
  closeLabel?: string;
  children: ReactNode;
}) {
  const theme = useTheme();

  return (
    // Translucent bars: on Android the sheet covers the whole screen; the safe area keeps content clear of them
    <Modal
      visible
      animationType="slide"
      presentationStyle="pageSheet"
      statusBarTranslucent
      navigationBarTranslucent
      onRequestClose={onClose}>
      <SafeAreaProvider>
        <ThemedView style={styles.fill}>
          <SafeAreaView style={[styles.fill, styles.sheet]} edges={['top', 'bottom']}>
            <View style={styles.sheetHeader}>
              <ThemedText type="subtitle" style={styles.sheetTitle}>
                {title}
              </ThemedText>
              <Pressable accessibilityRole="button" onPress={onClose} hitSlop={12}>
                <ThemedText type="smallBold" style={{ color: theme.primary }}>
                  {closeLabel}
                </ThemedText>
              </Pressable>
            </View>
            {children}
          </SafeAreaView>
        </ThemedView>
      </SafeAreaProvider>
    </Modal>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  field: { gap: Spacing.one },
  input: {
    minHeight: 48,
    borderWidth: 1,
    borderRadius: Spacing.two,
    paddingHorizontal: Spacing.three,
    justifyContent: 'center',
    fontSize: 16,
  },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: Spacing.two },
  chip: {
    borderWidth: 1,
    borderRadius: 999,
    paddingHorizontal: Spacing.three,
    paddingVertical: Spacing.two,
  },
  iosPicker: { alignItems: 'flex-start' },
  sheet: { paddingHorizontal: Spacing.three, gap: Spacing.two },
  sheetHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingVertical: Spacing.three,
    gap: Spacing.three,
  },
  sheetTitle: { flex: 1, fontSize: 22, lineHeight: 28 },
  search: { marginBottom: Spacing.one },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: Spacing.three,
    borderBottomWidth: StyleSheet.hairlineWidth,
    gap: Spacing.two,
  },
  rowText: { flex: 1, gap: 2 },
  empty: { padding: Spacing.four, textAlign: 'center' },
});
