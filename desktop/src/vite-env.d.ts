/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** The production server, from ECHOLEDGER_DEFAULT_SERVER at build time (vite.config.ts); empty when not set. */
  readonly VITE_DEFAULT_SERVER?: string;
  /** "1" only in a build for the owner's own trial: everything of Madad is there, also what is not good enough for customers. */
  readonly VITE_MADAD_ALL_ON?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
