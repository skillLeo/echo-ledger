// The v2 components draw with the app's one icon family (components/Icons.tsx and ControlIcons.tsx: outline glyphs on
// a 24-unit grid, one stroke, round ends, currentColor). This file only picks and names them; it draws nothing, so
// the one-icon rule keeps holding. The size comes from CSS (.el-icon), never from a number here.
import { ChatIcon, LucideArrowUpDownIcon, LucideCircleHelpIcon, LucideLogOutIcon, LucideMessageCircleQuestionIcon, LucideSendIcon } from "../../components/Icons";

export {
  LucideSearchIcon as SearchIcon,
  LucideXIcon as CloseIcon,
  LucideCheckIcon as CheckIcon,
  // People & projects: agreed, both sides said yes.
  LucideCheckCheckIcon as BothAgreedIcon,
  LucideChevronRightIcon as ChevronEndIcon,
  // PARITY 46: Windows' menu button (shell/AppMenu.tsx).
  LucideMenuIcon as MenuIcon,
  LucideChevronLeftIcon as ChevronStartIcon,
  LucideCircleAlertIcon as ErrorIcon,
  LucideCircleCheckIcon as ReadyIcon,
  LucideTriangleAlertIcon as WarningIcon,
  LucideInfoIcon as InfoIcon,
  LucideMicIcon as MicIcon,
  // V23-02: the Call Assistant's headset, Tools' wrench, Interviews' briefcase.
  LucideHeadsetIcon as HeadsetIcon,
  LucideWrenchIcon as ToolsIcon,
  LucideBriefcaseBusinessIcon as BriefcaseIcon,
  // V23-22: Get ready's composer and the Assistant page's choices.
  LucidePaperclipIcon as AttachIcon,
  LucideImageIcon as PhotoIcon,
  LucideHandshakeIcon as MeetingIcon,
  LucideGraduationCapIcon as PracticeIcon,
  // The pill's short statuses: the other side not heard, the microphone to check.
  LucideVolumeXIcon as SoundOffIcon,
  LucideMicOffIcon as MicOffIcon,
  LucidePhoneIcon as PhoneIcon,
  LucideCaptionsIcon as CaptionsIcon,
  LucideLanguagesIcon as LanguagesIcon,
  LucideBellIcon as BellIcon,
  LucideLockIcon as LockIcon,
  LucideHardDriveIcon as StorageIcon,
  LucideKeyboardIcon as KeyboardIcon,
  LucidePaletteIcon as AppearanceIcon,
  LucideShieldIcon as PrivacyIcon,
  LucideCircleHelpIcon as HelpIcon,
  LucideUserIcon as UserIcon,
  LucideCreditCardIcon as PlanIcon,
  LucideMonitorIcon as ScreenIcon,
  // SCR-01: the pill's screens button while screens are off for the recording.
  LucideMonitorOffIcon as ScreenOffIcon,
  LucideMaximize2Icon as OpenFullIcon,
  LucideCameraWarningIcon as CameraWarningIcon,
  LucideAudioLinesIcon as WaveIcon,
  LucideFilmIcon as FilmIcon,
  LucideFileTextIcon as TranscriptIcon,
  LucideUploadIcon as ShareIcon,
  LucideCircleDashedIcon as PendingIcon,
  LucideClockIcon as ClockIcon,
  LucideLayersIcon as VersionsIcon,
  LucideLogOutIcon as SignOutIcon,
  LucideCalendarIcon as CalendarIcon,
  LucideCopyIcon as CopyIcon,
  // Activity's server_problem (2.0.0-v).
  LucideServerIcon as ServerIcon,
  // The window's own buttons on Windows (UX-20): Restore is two windows, as the system draws it.
  LucideMinusIcon as WindowMinimizeIcon,
  LucideSquareIcon as WindowMaximizeIcon,
  LucideCopyIcon as WindowRestoreIcon,
  LucideSmartphoneIcon as DeviceIcon,
  LucideLaptopIcon as LaptopIcon,
  LucidePencilIcon as RenameIcon,
  LucideTagIcon as LabelIcon,
  LucidePinIcon as PinIcon,
  LucideBookmarkIcon as BookmarkIcon,
  // PIN-01: an on/off action's glyph while it is on (Unpin, Not important, Mark as read, Delete with plan).
  LucidePinOffIcon as PinOffIcon,
  LucideStarOffIcon as StarOffIcon,
  LucideMailOpenIcon as MailOpenIcon,
  LucideInfinityOffIcon as KeepOffIcon,
  LucideFolderInputIcon as MoveIcon,
  // A project's menu (projects_v2), as the phone's: Archive, Unarchive, New folder inside.
  LucideArchiveIcon as ArchiveIcon,
  LucideArchiveRestoreIcon as UnarchiveIcon,
  LucideFolderPlusIcon as NewFolderIcon,
  // PROJECTS_REDESIGN.md: All projects, the first row of the Projects sidebar.
  LucideLayoutGridIcon as AllProjectsIcon,
  LucideInfinityIcon as KeepIcon,
  LucideListChecksIcon as SelectIcon,
  LucideListFilterIcon as FilterIcon,
  LucideStarIcon as StarIcon,
  LucideMailIcon as MailIcon,
  LucideSendIcon as SendIcon,
  LucideArrowUpDownIcon as SortIcon,
  LucideArrowUpIcon as ArrowUpIcon,
  // The sidebar's Customize mode and Settings › Appearance › Sidebar: Move down, the drag handle, shown or hidden.
  LucideArrowDownIcon as ArrowDownIcon,
  LucideGripVerticalIcon as GripIcon,
  LucideEyeIcon as EyeIcon,
  LucideEyeOffIcon as EyeOffIcon,
  LucideRotateCcwIcon as BackIcon,
  LucideRotateCwIcon as ForwardIcon,
  LucideRadioIcon as RadioIcon,
  LucideLifeBuoyIcon as LifeBuoyIcon,
  LucideUserRoundPenIcon as UserRoundPenIcon,
  LucideFingerprintIcon as FingerprintIcon,
  LucideCommandIcon as CommandIcon,
  LucideCameraIcon as CameraIcon,
} from "../../components/Icons";
export {
  SourceAppIcon,
  TrashIcon,
  FolderIcon,
  LibraryIcon,
  HomeIcon,
  SettingsIcon,
  RecordIcon,
  SparkleIcon,
  InboxIcon,
  // DES-07: Ask has its own bubble (with a question), apart from the chat apps' bare one.
  LucideMessageCircleQuestionIcon as AskIcon,
  // DES-07: Setup & health is this computer checked, apart from ReadyIcon, the "ready" status.
  LucideMonitorCheckIcon as HealthIcon,
  // DES-07: a voice note is the hand-held microphone, apart from the microphone setting's and Dictation's (MicIcon).
  LucideMicVocalIcon as VoiceNoteIcon,
  // Help: WhatsApp support is the chat apps' bubble; Send feedback an idea.
  ChatIcon as ChatAppIcon,
  LucideLightbulbIcon as FeedbackIcon,
  StoreIcon,
  VideoIcon,
  SkipIcon,
  RefreshIcon,
  DownloadIcon,
  GlobeIcon as WebIcon,
  ColumnsIcon,
  SidebarIcon,
  LinkIcon,
  // A recording in a window of its own (the row menu's Open in new window).
  LucideExternalLinkIcon as OpenWindowIcon,
  PlusIcon,
  UsersIcon,
  RequestFilesIcon,
} from "../../components/Icons";
export { PlayIcon, PauseIcon, StopIcon, ChevronDownIcon, ChevronUpIcon, MoreIcon } from "../../components/ControlIcons";
// A row's "important" mark in its indicator slot (D12): the star, drawn in the warning colour, as the sidebar's Important
// view and Mark as important draw it (plan 6: important is the star, Not important the star slashed, on all three
// platforms); a row never names the glyph, only ImportantIcon.
export { LucideStarIcon as ImportantIcon } from "../../components/Icons";
// UX-07: the zoom's − beside PlusIcon (the avatar's row, the chip), and its glyph, a magnifier with +.
export { LucideMinusIcon as MinusIcon, LucideZoomInIcon as ZoomIcon } from "../../components/Icons";
export { LucideThumbsUpIcon as ThumbUpIcon, LucideThumbsDownIcon as ThumbDownIcon } from "../../components/Icons";

/**
 * The glyphs that point a way or read as text, mirrored in a right-to-left window like every chevron and arrow (D-231;
 * decided for all three platforms): sort, sign out, send, the speech bubbles (Ask's and the chat apps') and help's "?" (Urdu writes ؟
 * the other way round). Icon() gives them .el-icon--directional wherever they are drawn. The media player's skip back
 * and forward never are: time runs left to right in every language.
 */
export const MIRRORED_IN_RTL: ReadonlySet<unknown> = new Set([LucideArrowUpDownIcon, LucideLogOutIcon, LucideSendIcon, ChatIcon, LucideMessageCircleQuestionIcon, LucideCircleHelpIcon]);
