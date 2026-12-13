// 30 lines, 10 tool calls: list, 6 lookups in a loop, 2 in parallel, 1 user.
const { items } = await tools.list_ids({});
const found = [];
let total = 0;
for (const id of [...items, ...items].slice(0, 6)) {
  const item = await tools.get_item({ id });
  if (item.tags.includes('office')) {
    found.push(item.name);
  }
  total += item.price;
}
const [a, b] = await Promise.all([
  tools.get_item({ id: 1 }),
  tools.get_item({ id: 2 }),
]);
const user = await tools.get_user({ id: 7 });
const byTag = new Map();
for (const item of [a, b]) {
  for (const tag of item.tags) {
    byTag.set(tag, (byTag.get(tag) ?? 0) + 1);
  }
}
const summary = {
  user: user.name,
  total,
  found: [...new Set(found)].sort(),
  tags: Object.fromEntries(byTag),
};
console.log(`summary for ${user.name}`);
return summary;
