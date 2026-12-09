import { personInitials } from "../../lib/personInitials";

/**
 * A person's initials by the one rule (lib/personInitials.ts): "AS" for Ayesha Siddiqui; without a name, the email's
 * first letter; neither, none (the avatar shows the person icon).
 */
export function initials(name: string | null | undefined, email: string | null | undefined): string {
  return personInitials(name) || personInitials(email);
}
