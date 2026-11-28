/* Status code names. */
#include "dmsfz_types.h"

const char *dmsfz_status_string(dmsfz_status status)
{
    switch (status) {
    case DMSFZ_STATUS_OK:                     return "DMSFZ_STATUS_OK";
    case DMSFZ_STATUS_INVALID_PARAMETER:      return "DMSFZ_STATUS_INVALID_PARAMETER";
    case DMSFZ_STATUS_OUT_OF_RANGE:           return "DMSFZ_STATUS_OUT_OF_RANGE";
    case DMSFZ_STATUS_INSUFFICIENT_RESOURCES: return "DMSFZ_STATUS_INSUFFICIENT_RESOURCES";
    case DMSFZ_STATUS_OVERLAY_FULL:           return "DMSFZ_STATUS_OVERLAY_FULL";
    case DMSFZ_STATUS_BASE_IO_ERROR:          return "DMSFZ_STATUS_BASE_IO_ERROR";
    case DMSFZ_STATUS_OVERLAY_IO_ERROR:       return "DMSFZ_STATUS_OVERLAY_IO_ERROR";
    case DMSFZ_STATUS_CTL_IO_ERROR:           return "DMSFZ_STATUS_CTL_IO_ERROR";
    case DMSFZ_STATUS_CORRUPT:                return "DMSFZ_STATUS_CORRUPT";
    case DMSFZ_STATUS_UNSUPPORTED:            return "DMSFZ_STATUS_UNSUPPORTED";
    case DMSFZ_STATUS_BAD_STATE:              return "DMSFZ_STATUS_BAD_STATE";
    case DMSFZ_STATUS_OVERFLOW:               return "DMSFZ_STATUS_OVERFLOW";
    default:                                  return "DMSFZ_STATUS_UNKNOWN";
    }
}
