# Requires the installed package that replaces a required package instead of it,
# as composer-require-checker finds required packages only under their own name,
# like the subpackages of heptacom/heptaconnect-framework.
# Takes composer.json as input and vendor/composer/installed.json as $installed.
($installed[0] | (.packages // .)) as $packages
| ($packages | map(.name)) as $names
| ($packages | map(.name as $replacing | (.replace // {}) | keys[] | {key: ., value: $replacing}) | from_entries) as $replacedBy
| .require |= with_entries(
    .key as $package
    | if ($names | index($package)) == null and $replacedBy[$package] != null
      then .key = $replacedBy[$package]
      else .
      end
)
