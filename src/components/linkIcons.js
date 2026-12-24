// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The icons a link can carry, by the name its page stores: the Links widget and its editor
// draw from this one set.

import Home from 'vue-material-design-icons/Home.vue';
import Information from 'vue-material-design-icons/Information.vue';
import Email from 'vue-material-design-icons/Email.vue';
import Phone from 'vue-material-design-icons/Phone.vue';
import Web from 'vue-material-design-icons/Web.vue';
import FileDocument from 'vue-material-design-icons/FileDocument.vue';
import Download from 'vue-material-design-icons/Download.vue';
import Help from 'vue-material-design-icons/Help.vue';
import Cog from 'vue-material-design-icons/Cog.vue';
import Account from 'vue-material-design-icons/Account.vue';
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue';
import AccountMultiple from 'vue-material-design-icons/AccountMultiple.vue';
import AccountTie from 'vue-material-design-icons/AccountTie.vue';
import Calendar from 'vue-material-design-icons/Calendar.vue';
import ChartLine from 'vue-material-design-icons/ChartLine.vue';
import Briefcase from 'vue-material-design-icons/Briefcase.vue';
import School from 'vue-material-design-icons/School.vue';
import Star from 'vue-material-design-icons/Star.vue';
import Heart from 'vue-material-design-icons/Heart.vue';
import LightbulbOn from 'vue-material-design-icons/LightbulbOn.vue';
import Rocket from 'vue-material-design-icons/Rocket.vue';
import RocketLaunch from 'vue-material-design-icons/RocketLaunch.vue';
import Archive from 'vue-material-design-icons/Archive.vue';
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue';
import BookOpen from 'vue-material-design-icons/BookOpen.vue';
import HelpCircle from 'vue-material-design-icons/HelpCircle.vue';
import HandOkay from 'vue-material-design-icons/HandOkay.vue';
import ShieldCheck from 'vue-material-design-icons/ShieldCheck.vue';
import OpenSourceInitiative from 'vue-material-design-icons/OpenSourceInitiative.vue';
import Translate from 'vue-material-design-icons/Translate.vue';
import Responsive from 'vue-material-design-icons/Responsive.vue';
import OfficeBuilding from 'vue-material-design-icons/OfficeBuilding.vue';
import Newspaper from 'vue-material-design-icons/Newspaper.vue';
import Bullhorn from 'vue-material-design-icons/Bullhorn.vue';
import Forum from 'vue-material-design-icons/Forum.vue';
import Bug from 'vue-material-design-icons/Bug.vue';
import Github from 'vue-material-design-icons/Github.vue';
import Palette from 'vue-material-design-icons/Palette.vue';
import CodeTags from 'vue-material-design-icons/CodeTags.vue';
import Lifebuoy from 'vue-material-design-icons/Lifebuoy.vue';
import CurrencyUsd from 'vue-material-design-icons/CurrencyUsd.vue';
import Folder from 'vue-material-design-icons/Folder.vue';
import FolderMultiple from 'vue-material-design-icons/FolderMultiple.vue';
import Chat from 'vue-material-design-icons/Chat.vue';
import ViewColumn from 'vue-material-design-icons/ViewColumn.vue';
import FormSelect from 'vue-material-design-icons/FormSelect.vue';
import ClipboardCheck from 'vue-material-design-icons/ClipboardCheck.vue';
import ViewDashboard from 'vue-material-design-icons/ViewDashboard.vue';
import ImageMultiple from 'vue-material-design-icons/ImageMultiple.vue';
import Draw from 'vue-material-design-icons/Draw.vue';
import Puzzle from 'vue-material-design-icons/Puzzle.vue';
import Robot from 'vue-material-design-icons/Robot.vue';
import TableLarge from 'vue-material-design-icons/TableLarge.vue';
import BookOpenVariant from 'vue-material-design-icons/BookOpenVariant.vue';
import Poll from 'vue-material-design-icons/Poll.vue';
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue';
import Earth from 'vue-material-design-icons/Earth.vue';
import ShieldAccount from 'vue-material-design-icons/ShieldAccount.vue';
import Apps from 'vue-material-design-icons/Apps.vue';
import Cloud from 'vue-material-design-icons/Cloud.vue';
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue';
import LinkBoxVariant from 'vue-material-design-icons/LinkBoxVariant.vue';
import FormatText from 'vue-material-design-icons/FormatText.vue';
import Minus from 'vue-material-design-icons/Minus.vue';
import Contacts from 'vue-material-design-icons/Contacts.vue';
import MessageText from 'vue-material-design-icons/MessageText.vue';

const ICONS = {
  'home': Home,
  'information': Information,
  'email': Email,
  'phone': Phone,
  'web': Web,
  'file-document': FileDocument,
  'download': Download,
  'help': Help,
  'help-circle': HelpCircle,
  'cog': Cog,
  'account': Account,
  'account-group': AccountGroup,
  'account-multiple': AccountMultiple,
  'account-tie': AccountTie,
  'calendar': Calendar,
  'chart-line': ChartLine,
  'briefcase': Briefcase,
  'school': School,
  'star': Star,
  'heart': Heart,
  'lightbulb-on': LightbulbOn,
  'rocket': Rocket,
  'rocket-launch': RocketLaunch,
  'archive': Archive,
  'open-in-new': OpenInNew,
  'book-open': BookOpen,
  'hand-okay': HandOkay,
  'shield-check': ShieldCheck,
  'open-source-initiative': OpenSourceInitiative,
  'translate': Translate,
  'responsive': Responsive,
  'office-building': OfficeBuilding,
  'newspaper': Newspaper,
  'bullhorn': Bullhorn,
  'forum': Forum,
  'bug': Bug,
  'github': Github,
  'palette': Palette,
  'code-tags': CodeTags,
  'lifebuoy': Lifebuoy,
  'currency-usd': CurrencyUsd,
  'folder': Folder,
  'folder-multiple': FolderMultiple,
  'chat': Chat,
  'view-column': ViewColumn,
  'form-select': FormSelect,
  'clipboard-check': ClipboardCheck,
  'view-dashboard': ViewDashboard,
  'image-multiple': ImageMultiple,
  'draw': Draw,
  'puzzle': Puzzle,
  'robot': Robot,
  'table-large': TableLarge,
  'book-open-variant': BookOpenVariant,
  'poll': Poll,
  'calendar-clock': CalendarClock,
  'earth': Earth,
  'shield-account': ShieldAccount,
  'apps': Apps,
  'cloud': Cloud,
  'information-outline': InformationOutline,
  'link-box-variant': LinkBoxVariant,
  'format-text': FormatText,
  'minus': Minus,
  'contacts': Contacts,
  'message-text': MessageText,
};

/** The icon component for a stored name; a name the set lacks draws the external-link icon. */
export function linkIcon(name) {
  return ICONS[name] || OpenInNew;
}
