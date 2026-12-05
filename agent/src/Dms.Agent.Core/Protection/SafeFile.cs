namespace Dms.Agent.Core.Protection;

/// <summary>
/// Writes the agent's small state files (the maintenance state, the command journal) so that a virus scanner or an indexer that has just
/// noticed a file does not break them: such a program holds the new file open for a moment, and replacing or deleting a file that somebody
/// else has open fails with a sharing violation (or with "access denied").
/// </summary>
internal static class SafeFile
{
    /// <summary>How many times an operation is tried before the last failure is passed on (the waits add up to well under half a second).</summary>
    public const int Attempts = 6;

    /// <summary>Moves <paramref name="source"/> over <paramref name="destination"/>, trying again a few times when either file is busy.</summary>
    public static void ReplaceWithRetry(string source, string destination)
    {
        for (int attempt = 1; ; attempt++)
        {
            try
            {
                File.Move(source, destination, overwrite: true);
                return;
            }
            catch (Exception ex) when ((ex is IOException or UnauthorizedAccessException) && attempt < Attempts)
            {
                Thread.Sleep(25 * attempt);
            }
        }
    }

    /// <summary>Deletes the file (when there is one), trying again a few times when it is busy.</summary>
    public static void DeleteWithRetry(string path)
    {
        for (int attempt = 1; ; attempt++)
        {
            try
            {
                if (File.Exists(path))
                {
                    File.Delete(path);
                }

                return;
            }
            catch (Exception ex) when ((ex is IOException or UnauthorizedAccessException) && attempt < Attempts)
            {
                Thread.Sleep(25 * attempt);
            }
        }
    }

    /// <summary>Deletes the file when it can be deleted and says nothing when it cannot (clean-up of what a failed write left behind).</summary>
    public static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // A scanner has it; it is a temporary file with a name of its own and is of no use to anybody.
        }
    }
}
