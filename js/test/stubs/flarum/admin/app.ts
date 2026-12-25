// Flarum's admin app isn't booted in the tests: a translator that answers with the key (and the log's label).
export default {
  translator: { trans: (key: string) => (key.endsWith('log_label') ? 'Update log' : key) },
};
