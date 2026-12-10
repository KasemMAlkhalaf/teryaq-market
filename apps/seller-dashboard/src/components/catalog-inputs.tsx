'use client';

import type { Category, ProductAttribute } from '@teryaq/shared-types';
import { Field, Input, Select, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';

/** Every category, indented by depth, for a <select>. */
export function useFlatCategories() {
  const api = useApi();
  return useQuery({
    queryKey: ['categories-tree'],
    queryFn: () => api.catalog.categories(),
    staleTime: 5 * 60_000,
    select: (tree) => {
      const out: { id: number; slug: string; label: string }[] = [];
      const walk = (nodes: Category[], depth: number) => {
        for (const c of nodes) {
          out.push({ id: c.id, slug: c.slug, label: `${'— '.repeat(depth)}${c.name_ar}` });
          walk(c.children ?? [], depth + 1);
        }
      };
      walk(tree, 0);
      return out;
    },
  });
}

export function useBrands() {
  const api = useApi();
  return useQuery({ queryKey: ['brands'], queryFn: () => api.catalog.brands(), staleTime: 5 * 60_000 });
}

/** The specs a category's products have (its own and inherited). */
export function useCategoryAttributes(slug: string | undefined) {
  const api = useApi();
  return useQuery({
    queryKey: ['category', slug],
    queryFn: () => api.catalog.category(slug!),
    enabled: !!slug,
    select: (c) => c.attributes,
  });
}

export type SpecValues = Record<string, string | number | boolean | null>;

/** One input per spec, typed by the attribute (number, yes/no, list, text). */
export function SpecInputs({ attributes, values, onChange, errors }: {
  attributes: ProductAttribute[];
  values: SpecValues;
  onChange: (values: SpecValues) => void;
  errors?: (code: string) => string | undefined;
}) {
  if (attributes.length === 0) return <p className="text-sm text-muted">لا مواصفات معرّفة لهذا القسم.</p>;
  const set = (code: string, value: string | number | boolean | null) => onChange({ ...values, [code]: value });
  return (
    <div className="grid gap-3 sm:grid-cols-2">
      {attributes.map((a) => {
        const label = `${a.name_ar}${a.unit ? ` (${a.unit})` : ''}${a.is_required ? ' *' : ''}`;
        const v = values[a.code];
        return (
          <Field key={a.code} label={label} error={errors?.(`attributes.${a.code}`)}>
            {(id) =>
              a.type === 'boolean' ? (
                <Select id={id} value={v === true ? '1' : v === false ? '0' : ''} onChange={(e) => set(a.code, e.target.value === '' ? null : e.target.value === '1')}>
                  <option value="">—</option>
                  <option value="1">نعم</option>
                  <option value="0">لا</option>
                </Select>
              ) : a.type === 'option' ? (
                <Select id={id} value={String(v ?? '')} onChange={(e) => set(a.code, e.target.value || null)}>
                  <option value="">—</option>
                  {(a.options ?? []).map((o) => <option key={o} value={o}>{o}</option>)}
                </Select>
              ) : (
                <Input
                  id={id}
                  inputMode={a.type === 'number' ? 'decimal' : undefined}
                  value={v === null || v === undefined ? '' : String(v)}
                  onChange={(e) => set(a.code, e.target.value === '' ? null : a.type === 'number' && !Number.isNaN(Number(e.target.value)) ? Number(e.target.value) : e.target.value)}
                />
              )
            }
          </Field>
        );
      })}
    </div>
  );
}
