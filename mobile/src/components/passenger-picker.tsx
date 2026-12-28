import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, StyleSheet, TextInput, View } from 'react-native';

import { searchPassengers, type Person, type TripOptions } from '@/api/endpoints/trip-request';
import { ChoiceRow, SheetFrame } from '@/components/form-fields';
import { ThemedText } from '@/components/themed-text';
import { Button } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

type Props = {
  value: Person[];
  onChange: (people: Person[]) => void;
  groups: TripOptions['user_groups'];
  /** The user, for "Add me" */
  me: Person | null;
  error?: string;
};

function describe(person: Person): string {
  return [person.employee_id, person.department].filter(Boolean).join(' · ');
}

/**
 * The trip's passengers: the people chosen so far (each can be removed),
 * "Add me", and a search sheet by name or employee ID, with the user
 * groups as a shortcut to add several at once.
 */
export function PassengerPicker({ value, onChange, groups, me, error }: Props) {
  const theme = useTheme();
  const [open, setOpen] = useState(false);
  const chosen = new Set(value.map((person) => person.id));
  const add = (people: Person[]) => onChange([...value, ...people.filter((person) => !chosen.has(person.id))]);

  return (
    <View style={styles.container}>
      {value.map((person) => (
        <View key={person.id} style={[styles.person, { borderColor: theme.border }]}>
          <View style={styles.personText}>
            <ThemedText>{person.name}</ThemedText>
            {describe(person) ? (
              <ThemedText type="small" themeColor="textSecondary">
                {describe(person)}
              </ThemedText>
            ) : null}
          </View>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={`Remove ${person.name}`}
            hitSlop={12}
            onPress={() => onChange(value.filter((other) => other.id !== person.id))}>
            <ThemedText style={{ color: theme.danger, fontWeight: 700 }}>Remove</ThemedText>
          </Pressable>
        </View>
      ))}

      {error ? (
        <ThemedText type="small" style={{ color: theme.danger }}>
          {error}
        </ThemedText>
      ) : null}

      <View style={styles.buttons}>
        {me && !chosen.has(me.id) ? (
          <View style={styles.button}>
            <Button title="Add me" variant="secondary" onPress={() => add([me])} />
          </View>
        ) : null}
        <View style={styles.button}>
          <Button title="Add passengers" variant="secondary" onPress={() => setOpen(true)} />
        </View>
      </View>

      {open ? (
        <PassengerSearchSheet
          chosen={chosen}
          groups={groups}
          onToggle={(person) =>
            chosen.has(person.id) ? onChange(value.filter((other) => other.id !== person.id)) : add([person])
          }
          onAddGroup={add}
          onClose={() => setOpen(false)}
        />
      ) : null}
    </View>
  );
}

type SheetProps = {
  chosen: Set<number>;
  groups: TripOptions['user_groups'];
  onToggle: (person: Person) => void;
  onAddGroup: (people: Person[]) => void;
  onClose: () => void;
};

function PassengerSearchSheet({ chosen, groups, onToggle, onAddGroup, onClose }: SheetProps) {
  const theme = useTheme();
  const [search, setSearch] = useState('');
  // Search once typing pauses, not on every letter
  const [term, setTerm] = useState('');
  useEffect(() => {
    const timer = setTimeout(() => setTerm(search.trim()), 300);
    return () => clearTimeout(timer);
  }, [search]);

  const query = useQuery({
    queryKey: ['passenger-search', term],
    queryFn: () => searchPassengers(term),
    staleTime: 60_000,
  });
  const usefulGroups = term === '' ? groups.filter((group) => group.users.length > 0) : [];

  return (
    <SheetFrame title="Add passengers" closeLabel="Done" onClose={onClose}>
      <TextInput
        value={search}
        onChangeText={setSearch}
        placeholder="Name or employee ID"
        placeholderTextColor={theme.textSecondary}
        autoCorrect={false}
        autoFocus
        style={[styles.search, { color: theme.text, backgroundColor: theme.background, borderColor: theme.border }]}
      />
      <FlatList
        data={query.data ?? []}
        keyExtractor={(person) => String(person.id)}
        keyboardShouldPersistTaps="handled"
        ListHeaderComponent={
          usefulGroups.length > 0 ? (
            <View style={styles.groups}>
              <ThemedText type="smallBold" themeColor="textSecondary">
                Groups
              </ThemedText>
              {usefulGroups.map((group) => (
                <ChoiceRow
                  key={group.id}
                  label={`Add ${group.name}`}
                  detail={`${group.users.length} ${group.users.length === 1 ? 'person' : 'people'}`}
                  selected={group.users.every((person) => chosen.has(person.id))}
                  onPress={() => onAddGroup(group.users)}
                />
              ))}
              <ThemedText type="smallBold" themeColor="textSecondary" style={styles.peopleHeading}>
                People
              </ThemedText>
            </View>
          ) : undefined
        }
        ListEmptyComponent={
          query.isPending ? (
            <ActivityIndicator color={theme.primary} style={styles.empty} />
          ) : (
            <ThemedText themeColor={query.isError ? undefined : 'textSecondary'} style={[styles.empty, query.isError && { color: theme.danger }]}>
              {query.isError ? query.error.message : `No one matches “${term}”.`}
            </ThemedText>
          )
        }
        renderItem={({ item }) => (
          <ChoiceRow label={item.name} detail={describe(item)} selected={chosen.has(item.id)} onPress={() => onToggle(item)} />
        )}
      />
    </SheetFrame>
  );
}

const styles = StyleSheet.create({
  container: { gap: Spacing.two },
  person: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
    borderRadius: Spacing.two,
    padding: Spacing.two,
    gap: Spacing.two,
  },
  personText: { flex: 1, gap: 2 },
  buttons: { flexDirection: 'row', gap: Spacing.two },
  button: { flex: 1 },
  search: {
    minHeight: 48,
    borderWidth: 1,
    borderRadius: Spacing.two,
    paddingHorizontal: Spacing.three,
    fontSize: 16,
  },
  groups: { gap: Spacing.one, paddingTop: Spacing.two },
  peopleHeading: { marginTop: Spacing.three },
  empty: { padding: Spacing.four, textAlign: 'center' },
});
