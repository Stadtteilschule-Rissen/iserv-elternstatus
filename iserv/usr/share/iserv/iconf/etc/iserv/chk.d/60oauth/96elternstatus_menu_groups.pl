#!/usr/bin/perl -CSDAL
# iserv-elternstatus: sync the menu entry's visibility with the setting ElternstatusMenuGroups.
# Empty setting = no check at all, so visibility stays as set under Verwaltung > Navigation.
use strict;
use warnings;
use IServ::Conf;
our $conf;

my @groups = grep { length } map { lc } @{ $conf->{ElternstatusMenuGroups} // [] };
exit 0 unless @groups;

# SQL string literals; the command sits inside "..." in the chk line, so escape for the shell too.
my $list = 'ARRAY[' . join(',', map { (my $s = $_) =~ s/'/''/g; $s =~ s/(["\\`\$])/\\$1/g; "'$s'" } @groups) . ']';
my $item = q{SELECT id FROM config_ui_menu_item WHERE uri LIKE '%/elternstatus/%'};
# to_jsonb(g)->>'group': the account column is named "group", which would need double quotes here.
my $wanted = qq{SELECT g.uuid FROM idm_group g WHERE g.deleted IS NULL
                  AND (lower(to_jsonb(g)->>'group') = ANY($list) OR lower(g.name) = ANY($list))};

print <<EOT;
# iserv-elternstatus: menu visibility from Verwaltung > Einstellungen > Modul: Elternstatus
Test "elternstatus: menu visibility"
  psql_auto iserv postgres -Atc "
      SELECT NOT EXISTS ($item)
          -- no name matched (typo): leave it, an entry without groups would be visible to everyone
          OR NOT EXISTS ($wanted)
          OR (SELECT coalesce(array_agg(DISTINCT group_id ORDER BY group_id), '{}') FROM config_ui_menu_item_group
              WHERE item_id IN ($item))
           = (SELECT coalesce(array_agg(DISTINCT uuid ORDER BY uuid), '{}') FROM ($wanted) w)
    " | grep -qx t
  ---
  psql_auto iserv postgres -c "
      DELETE FROM config_ui_menu_item_group WHERE item_id IN ($item);
      INSERT INTO config_ui_menu_item_group (item_id, group_id) SELECT i.id, w.uuid FROM ($item) i, ($wanted) w;
    "
EOT
